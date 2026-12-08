<?php
/**
 * wp-introspect REST API.
 *
 * Implements the contract at docs/introspect-rest-contract.md:
 *
 *   POST /wpcursor/v1/introspect/diagnostics
 *   POST /wpcursor/v1/introspect/fs-list
 *   POST /wpcursor/v1/introspect/fs-read
 *   POST /wpcursor/v1/introspect/db-schema
 *   POST /wpcursor/v1/introspect/db-query   (IntrospectSqlApi, full edition only)
 *   POST /wpcursor/v1/introspect/db-write   (IntrospectSqlApi, full edition only)
 *   POST /wpcursor/v1/introspect/log-tail
 *   POST /wpcursor/v1/introspect/abilities-list
 *   POST /wpcursor/v1/introspect/ability-get
 *   POST /wpcursor/v1/introspect/ability-run
 *   POST /wpcursor/v1/introspect/ability-gates
 *
 * Auth identical to AcfHttpEndpoint: Security::hasValidLicense() +
 * DomainLock::verifyDomain(). No nonce, no manage_options.
 *
 * Rate limit: dedicated bucket `introspect` — 60/min and 1000/hr per site_id.
 *
 * @package WPOS\Introspect
 */

namespace WPOS\Introspect;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Core\Edition;
use WPOS\Core\LegacyProtocol;
use WPOS\Security\DomainLock;

/**
 * Read-only host introspection endpoints for the wp-introspect MCP.
 */
class IntrospectApi
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;
    private const ROUTE_PREFIX = '/introspect';

    // Rate limit: 60 calls per minute, 1000 calls per hour, per site_id.
    private const RL_PER_MINUTE = 60;
    private const RL_PER_HOUR = 1000;
    // wp_api_* (route /introspect/api) is a general-purpose door that agents use as their main call path,
    // so it has its own bucket and higher ceilings instead of sharing the 60/min diagnostics bucket.
    private const RL_API_PER_MINUTE = 300;
    private const RL_API_PER_HOUR = 6000;
    // Read-only file reads (fs-read, fs-list) have their own, larger bucket: an agent reading a plugin's source
    // legitimately makes dozens of calls in a batch. Charged only after the caller's credential is verified, so
    // anonymous traffic cannot spend it. Writes, SQL and diagnostics keep the strict bucket above.
    private const RL_READ_PER_MINUTE = 300;
    private const RL_READ_PER_HOUR = 6000;

    // Filesystem caps.
    private const FS_LIST_MAX_ENTRIES = 5000;
    private const FS_READ_MAX_BYTES = 4194304; // 4 MB
    private const FS_READ_DEFAULT_BYTES = 1048576; // 1 MB

    // Log tail caps.
    private const LOG_TAIL_DEFAULT_LINES = 200;
    private const LOG_TAIL_MAX_LINES = 2000;
    private const LOG_TAIL_MAX_BYTES = 52428800; // 50 MB

    /**
     * Register endpoints. Called from Plugin::initChat() (or rest_api_init).
     */
    public function register(): void
    {
        if (did_action('rest_api_init')) {
            $this->registerRoutes();
        } else {
            add_action('rest_api_init', [$this, 'registerRoutes']);
        }
    }

    public function registerRoutes(): void
    {
        $routes = [
            'diagnostics' => 'handleDiagnostics',
            'fs-list'     => 'handleFsList',
            'fs-read'     => 'handleFsRead',
            'db-schema'   => 'handleDbSchema',
            'log-tail'    => 'handleLogTail',
            'abilities-list' => 'handleAbilitiesList',
            'ability-get'    => 'handleAbilityGet',
            'ability-run'    => 'handleAbilityRun',
            'ability-gates'  => 'handleAbilityGates',
            // wp_api_* (default-deny REST door, SiteMcp/Api/ApiGateway). Acts as the
            // acting user the backend bound to the session (X-WPCursor-Acting-User-Id).
            'api'            => 'handleApi',
        ];

        foreach ($routes as $slug => $method) {
            register_rest_route(self::NAMESPACE, self::ROUTE_PREFIX . '/' . $slug, [
                [
                    'methods' => 'POST',
                    'callback' => [$this, $method],
                    'permission_callback' => [$this, 'checkPermission'],
                ],
            ]);
        }

        // db-query / db-write: full edition only (introspect_sql). The free
        // package does not ship IntrospectSqlApi.
        if (Edition::allows('introspect_sql')) {
            $sql = new IntrospectSqlApi();
            foreach (['db-query' => 'handleDbQuery', 'db-write' => 'handleDbWrite'] as $slug => $method) {
                register_rest_route(self::NAMESPACE, self::ROUTE_PREFIX . '/' . $slug, [
                    [
                        'methods' => 'POST',
                        'callback' => [$sql, $method],
                        'permission_callback' => [$sql, 'checkPermission'],
                    ],
                ]);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Permission / auth
    // ---------------------------------------------------------------------

    /**
     * Authorize an introspect request.
     *
     * Matches AcfHttpEndpoint::checkPermission(): the site-global license +
     * domain-lock checks are a precondition, but they are NOT sufficient on
     * their own. The caller must also present a valid credential — a signed
     * request token or the shared MCP API key — exactly like every other
     * MCP-facing endpoint in this plugin.
     *
     * SECURITY: license/domain are site-global (they answer "is this site
     * licensed?", not "who is calling?"). Without the caller-credential gate
     * below, every introspect route (arbitrary SELECT, fs-read, log-tail,
     * db-schema) is reachable by any anonymous internet request to a licensed
     * site. The backend's wp-introspect MCP client already sends
     * `X-MCP-API-Key`, so requiring it here does not break legitimate callers.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        // wp_api_* (/introspect/api) exists only while the v2 tool surface is switched on for this site (default off).
        // Answered before the licence, rate-limit or credential checks, with the same 404 WordPress gives for a route
        // that is not registered, so a site that never enabled it neither runs it nor reveals it.
        if ($this->isApiRoute($request) && !$this->apiDoorOpen()) {
            return new \WP_Error('rest_no_route', __('No route was found matching the URL and request method.', 'ai-agent-for-wpos'), ['status' => 404]);
        }

        if (!Security::hasValidLicense()) {
            return false;
        }

        $domainCheck = DomainLock::verifyDomain();
        if (empty($domainCheck['valid'])) {
            Security::logEvent('domain_lock_blocked_introspect', [
                'code' => $domainCheck['code'] ?? '',
                'ip' => Security::getClientIp(),
                'method' => $request->get_method(),
            ]);
            return false;
        }

        // Rate limit (dedicated bucket). The read-only file routes are charged after the credential check below.
        $readRoute = $this->isReadRoute($request);
        if (!$readRoute) {
            $wait = $this->rateLimitRetryAfter($request);
            if ($wait > 0) {
                return $this->rateLimitedError($wait);
            }
        }

        // Caller credential (required). Signed request token preferred,
        // shared MCP API key accepted.
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            if ($this->verifyRequestToken($requestToken)) {
                return $this->chargeReadBucket($request, $readRoute);
            }
            Security::logEvent('introspect_denied', [
                'reason' => 'invalid_request_token',
                'ip' => Security::getClientIp(),
                'route' => $request->get_route(),
            ]);
            return false;
        }

        $apiKey = (string) $request->get_header('X-MCP-API-Key');
        $storedKey = Security::getMcpApiKey();
        if ($apiKey !== '' && !empty($storedKey) && hash_equals($storedKey, $apiKey)) {
            return $this->chargeReadBucket($request, $readRoute);
        }

        Security::logEvent('introspect_denied', [
            'reason' => 'missing_or_invalid_credential',
            'ip' => Security::getClientIp(),
            'route' => $request->get_route(),
        ]);
        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /** @return true|\WP_Error */
    private function chargeReadBucket(\WP_REST_Request $request, bool $readRoute)
    {
        if (!$readRoute) {
            return true;
        }
        $wait = $this->rateLimitRetryAfter($request);

        return $wait > 0 ? $this->rateLimitedError($wait) : true;
    }

    /**
     * The 429 for a spent bucket: names the wait, and sends it as Retry-After.
     * The wait is what is left of the current window, never a fresh one.
     */
    private function rateLimitedError(int $retryAfter): \WP_Error
    {
        $addHeader = null;
        $addHeader = static function ($response) use ($retryAfter, &$addHeader) {
            if ($response instanceof \WP_REST_Response && $response->get_status() === 429) {
                $response->header('Retry-After', (string) $retryAfter);
            }
            remove_filter('rest_post_dispatch', $addHeader);
            return $response;
        };
        add_filter('rest_post_dispatch', $addHeader);

        return new \WP_Error(
            'wpos_introspect_rate_limited',
            sprintf(
                /* translators: %d: seconds */
                __('Rate limit exceeded for introspect endpoints. Retry in %d seconds.', 'ai-agent-for-wpos'),
                $retryAfter
            ),
            ['status' => 429, 'error' => 'rate_limited', 'retry_after' => $retryAfter]
        );
    }

    /** fs-read / fs-list: read-only file access, rate limited in a larger bucket. */
    private function isReadRoute(?\WP_REST_Request $request): bool
    {
        if ($request === null) {
            return false;
        }
        $route = strtolower(rtrim((string) $request->get_route(), '/'));
        $prefix = strtolower(self::ROUTE_PREFIX);

        return str_ends_with($route, $prefix . '/fs-read') || str_ends_with($route, $prefix . '/fs-list');
    }

    /**
     * Verify a signed request token from the backend.
     *
     * Mirrors AcfHttpEndpoint::verifyRequestToken(): HMAC-SHA256 over
     * timestamp + nonce + site_id, keyed by the shared MCP API key, with a
     * 5-minute freshness window.
     */
    private function verifyRequestToken(string $token): bool
    {
        try {
            $decoded = json_decode(base64_decode($token), true);
            if (!$decoded || !isset($decoded['timestamp'], $decoded['nonce'], $decoded['signature'])) {
                return false;
            }

            $age = time() - (int) $decoded['timestamp'];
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

    /** WordPress matches routes case-insensitively, so `/introspect/API` is the api door too. */
    private function isApiRoute(?\WP_REST_Request $request): bool
    {
        return $request !== null && str_ends_with(strtolower(rtrim((string) $request->get_route(), '/')), strtolower(self::ROUTE_PREFIX) . '/api');
    }

    /** Same switch as the site MCP's wp_api_* tools: the v2 tool surface for this site. Default off. */
    private function apiDoorOpen(): bool
    {
        return class_exists(\WPOS\SiteMcp\Api\ApiGateway::class) && \WPOS\SiteMcp\Api\ApiGateway::siteMcpEnabled();
    }

    /**
     * Spend one call from the bucket this request belongs to, per site_id.
     *
     * Buckets (rolling window via two transients): diagnostics, db-schema, db-query, log-tail and abilities
     * 60/min and 1000/hr; the read-only file routes (fs-read, fs-list, `read_` keys) and the api door
     * (`/introspect/api`, `api_` keys) have their own larger ones (RL_READ_*, RL_API_*).
     *
     * Only the dispatch itself spends. WordPress core calls permission_callback a second time after dispatch
     * (rest_send_allow_header on rest_post_dispatch) just to build the Allow header; that pass must not be charged.
     *
     * @return int 0 when allowed, else the seconds until the window that is full ends (at least 1)
     */
    private function rateLimitRetryAfter(?\WP_REST_Request $request = null): int
    {
        if (doing_filter('rest_post_dispatch')) {
            return 0;
        }
        $isApi = $this->isApiRoute($request);
        $isRead = !$isApi && $this->isReadRoute($request);
        $perMinute = $isApi ? self::RL_API_PER_MINUTE : ($isRead ? self::RL_READ_PER_MINUTE : self::RL_PER_MINUTE);
        $perHour = $isApi ? self::RL_API_PER_HOUR : ($isRead ? self::RL_READ_PER_HOUR : self::RL_PER_HOUR);
        $bucket = $isApi ? 'api_' : ($isRead ? 'read_' : '');
        $siteId = (string) get_option('wpos_site_id', '');
        if ($siteId === '') {
            $siteId = 'unknown_' . md5(Security::getClientIp());
        }
        $bucketKey = $bucket . md5($siteId);

        $now = time();

        // Per-minute window.
        $minKey = 'wpos_introspect_rl_m_' . $bucketKey;
        $minData = get_transient($minKey);
        if ($minData === false || !is_array($minData) || ($now - (int) ($minData['start'] ?? 0)) >= 60) {
            $minData = ['start' => $now, 'count' => 0];
        }
        if (($minData['count'] ?? 0) >= $perMinute) {
            return max(1, (int) $minData['start'] + 60 - $now);
        }

        // Per-hour window.
        $hrKey = 'wpos_introspect_rl_h_' . $bucketKey;
        $hrData = get_transient($hrKey);
        if ($hrData === false || !is_array($hrData) || ($now - (int) ($hrData['start'] ?? 0)) >= 3600) {
            $hrData = ['start' => $now, 'count' => 0];
        }
        if (($hrData['count'] ?? 0) >= $perHour) {
            return max(1, (int) $hrData['start'] + 3600 - $now);
        }

        // Both windows have room: spend from both (a refused call spends nothing).
        $minData['count']++;
        set_transient($minKey, $minData, 120);
        $hrData['count']++;
        set_transient($hrKey, $hrData, 7200);

        return 0;
    }

    // ---------------------------------------------------------------------
    // Response helpers
    // ---------------------------------------------------------------------

    protected function ok(array $payload, int $tookMs, ?int $rowsOut = null, ?string $endpoint = null, array $auditArgs = []): \WP_REST_Response
    {
        // Audit log (best-effort, never fails the request).
        if ($endpoint !== null) {
            $this->writeAudit($endpoint, $auditArgs, 'ok', null, $payload, $tookMs, $rowsOut);
        }

        return new \WP_REST_Response([
            'ok' => true,
            'data' => $payload,
            'took_ms' => $tookMs,
        ], 200);
    }

    protected function error(int $status, string $code, string $message, ?string $reason = null, ?string $endpoint = null, array $auditArgs = [], int $tookMs = 0): \WP_REST_Response
    {
        $body = [
            'code' => $code,
            'message' => $message,
            'data' => array_filter([
                'status' => $status,
                'reason' => $reason,
            ], static function ($v) { return $v !== null; }),
        ];

        if ($endpoint !== null) {
            $outcome = ($status >= 500) ? 'error' : 'denied';
            $this->writeAudit($endpoint, $auditArgs, $outcome, $reason, $body, $tookMs, null);
        }

        $response = new \WP_REST_Response($body, $status);
        if ($status === 429) {
            $response->header('Retry-After', '60');
        }
        return $response;
    }

    /**
     * Best-effort audit log writer. Swallows all errors.
     */
    private function writeAudit(string $endpoint, array $args, string $outcome, ?string $reason, $payload, int $tookMs, ?int $rowsOut): void
    {
        try {
            global $wpdb;
            $table = $wpdb->prefix . 'wpos_introspect_log';

            // Lazy check — if table doesn't exist (migration hasn't run), skip silently.
            static $tableExists = null;
            if ($tableExists === null) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $tableExists = (bool) $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
            }
            if (!$tableExists) {
                return;
            }

            $canonicalArgs = wp_json_encode($args);
            if ($canonicalArgs === false) {
                $canonicalArgs = '';
            }

            $argsHash = hash('sha256', $canonicalArgs);
            $argsPreview = $this->buildArgsPreview($endpoint, $args);

            $bytesOut = is_string($payload) ? strlen($payload) : strlen((string) wp_json_encode($payload));

            $sessionId = '';
            if (isset($_SERVER[\WPOS\Core\LegacyProtocol::SERVER_SESSION])) {
                $sessionId = substr((string) sanitize_text_field((string) $_SERVER[\WPOS\Core\LegacyProtocol::SERVER_SESSION]), 0, 64);
            }

            $siteId = (string) get_option('wpos_site_id', '');

            $wpdb->insert(
                $table,
                [
                    'site_id'      => substr($siteId, 0, 64),
                    'endpoint'     => substr($endpoint, 0, 32),
                    'args_hash'    => $argsHash,
                    'args_preview' => $argsPreview,
                    'bytes_out'    => max(0, (int) $bytesOut),
                    'rows_out'     => $rowsOut !== null ? max(0, (int) $rowsOut) : null,
                    'took_ms'      => max(0, (int) $tookMs),
                    'outcome'      => substr($outcome, 0, 16),
                    'reason'       => $reason !== null ? substr($reason, 0, 64) : null,
                    'session_id'   => $sessionId !== '' ? $sessionId : null,
                    'created_at'   => current_time('mysql', true),
                ],
                ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s']
            );
        } catch (\Throwable $e) {
            // Never let audit failures break a request.
        }
    }

    /**
     * Build an args_preview string for the audit log:
     *  - fs-read/fs-list: the path, raw.
     *  - db-query: first 200 chars of SQL with string literals collapsed to '?'.
     *  - others: JSON-encoded args, truncated.
     * Always capped at 255 chars.
     */
    private function buildArgsPreview(string $endpoint, array $args): string
    {
        if (in_array($endpoint, ['fs-read', 'fs-list'], true)) {
            $preview = (string) ($args['path'] ?? '');
        } elseif ($endpoint === 'db-query') {
            $sql = (string) ($args['sql'] ?? '');
            // Collapse single- and double-quoted string literals to '?'.
            $redacted = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $sql);
            $redacted = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', "'?'", (string) $redacted);
            $preview = substr((string) $redacted, 0, 200);
        } elseif ($endpoint === 'log-tail') {
            $preview = 'source=' . (string) ($args['source'] ?? '') . ' lines=' . (int) ($args['lines'] ?? 0);
        } elseif ($endpoint === 'db-schema') {
            $preview = 'table=' . (string) ($args['table'] ?? 'null');
        } elseif ($endpoint === 'ability-get' || $endpoint === 'ability-run') {
            // Name only: an ability's input can carry anything.
            $preview = 'name=' . (is_string($args['name'] ?? null) ? $args['name'] : '');
            if ($endpoint === 'ability-run' && filter_var($args['allow_mutations'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $preview .= ' allow_mutations=1';
            }
        } else {
            $json = (string) wp_json_encode($args);
            $preview = $json !== '' ? $json : '';
        }
        return substr($preview, 0, 255);
    }

    protected function readJsonBody(\WP_REST_Request $request): array
    {
        $params = $request->get_json_params();
        if (is_array($params)) {
            return $params;
        }
        $raw = $request->get_body();
        if ($raw === '' || $raw === null) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    // ---------------------------------------------------------------------
    // abilities — WordPress Abilities API (WP 6.9+), see AbilitiesBridge
    // ---------------------------------------------------------------------

    public function handleAbilitiesList(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        $payload = (new AbilitiesBridge())->listAbilities($args);

        return $this->ok($payload, (int) (microtime(true) * 1000) - $start, (int) $payload['returned'], 'abilities-list', $args);
    }

    public function handleAbilityGet(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        $payload = (new AbilitiesBridge())->describe(is_string($args['name'] ?? null) ? $args['name'] : '');
        if (is_wp_error($payload)) {
            return $this->abilityError($payload, 'ability-get', $args, $start);
        }

        return $this->ok($payload, (int) (microtime(true) * 1000) - $start, null, 'ability-get', $args);
    }

    /**
     * Ability gates: which plugins could register abilities but do not, and
     * the levers to open them. One route, an `action` in the body, because
     * this is the WPOS agent's door (MCP key) and it needs all of them:
     *
     *   status        (default) providers, dormant plugins, rules, exposed
     *   set_provider  { provider, enabled }
     *   add_rule      { rule: { type, label, plugin, ... } }
     *   set_rule      { rule_id, enabled }
     *   delete_rule   { rule_id }
     *   expose        { ability, enabled }
     */
    public function handleAbilityGates(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);
        $action = is_string($args['action'] ?? null) ? $args['action'] : 'status';
        $enabled = filter_var($args['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $gates = \WPOS\Abilities\Providers\Gates::class;

        // Opening a gate reconfigures the site. When a named WordPress user is
        // behind the session (a team member chatting with WPOS), it needs
        // their manage_options; an owner/automation session keeps the key's trust.
        $acting = $this->actingUser($request);
        if (is_wp_error($acting)) {
            return $this->abilityError($acting, 'ability-gates', ['action' => $action], $start);
        }
        if ($action !== 'status' && $acting instanceof \WP_User && !user_can($acting, 'manage_options')) {
            $denied = \WPOS\Rest\ActionCapabilities::denied('change which plugin abilities are switched on', $acting);
            return $this->abilityError($denied, 'ability-gates', ['action' => $action], $start);
        }

        switch ($action) {
            case 'status':
                $result = true;
                break;
            case 'set_provider':
                $result = $gates::setProvider((string) ($args['provider'] ?? ''), $enabled);
                break;
            case 'add_rule':
                $result = $gates::addRule(is_array($args['rule'] ?? null) ? $args['rule'] : [], 'agent');
                break;
            case 'set_rule':
                $result = $gates::setRuleEnabled((string) ($args['rule_id'] ?? ''), $enabled);
                break;
            case 'delete_rule':
                $result = $gates::deleteRule((string) ($args['rule_id'] ?? ''));
                break;
            case 'expose':
                $result = $gates::expose((string) ($args['ability'] ?? ''), $enabled);
                break;
            default:
                $result = new \WP_Error('wpos_invalid_action', 'Unknown action. Use status, set_provider, add_rule, set_rule, delete_rule or expose.', ['status' => 400]);
        }

        $audit = ['action' => $action];
        if (is_wp_error($result)) {
            return $this->abilityError($result, 'ability-gates', $audit, $start);
        }

        $payload = [
            'action' => $action,
            'rule'   => is_array($result) ? $result : null,
            'gates'  => $gates::status(!empty($args['rescan'])),
        ];

        return $this->ok($payload, (int) (microtime(true) * 1000) - $start, null, 'ability-gates', $audit);
    }

    /**
     * POST /wpcursor/v1/introspect/api { op: search|details|read|write, ...args }
     * Always 200 for a policy answer: the body is {ok:true,...} or {ok:false,error:{...}} so the
     * backend can hand the model the exact next call. Transport/auth problems keep their HTTP codes.
     */
    public function handleApi(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        if (!$this->apiDoorOpen()) { // belt and braces: checkPermission already answered 404
            return new \WP_REST_Response(['code' => 'rest_no_route', 'message' => 'No route was found matching the URL and request method.', 'data' => ['status' => 404]], 404);
        }
        $args = $this->readJsonBody($request);
        $op = is_string($args['op'] ?? null) ? $args['op'] : '';
        if (!class_exists(\WPOS\SiteMcp\Api\ApiGateway::class)) {
            return $this->error(501, \WPOS\Core\LegacyProtocol::ERR_API_UNAVAILABLE, 'wp_api_* is not available in this plugin version.', 'plugin_outdated', 'api', ['op' => $op]);
        }
        $acting = $this->actingUser($request);
        if (is_wp_error($acting)) {
            return $this->abilityError($acting, 'api', ['op' => $op], $start);
        }
        $actingId = $acting instanceof \WP_User ? (int) $acting->ID : null;
        $g = \WPOS\SiteMcp\Api\ApiGateway::class;
        switch ($op) {
            case 'search':
                $result = $g::search($args);
                break;
            case 'details':
                $result = $g::details($args);
                break;
            case 'read':
                $result = $g::read($args, $actingId);
                break;
            case 'write':
                $result = $g::write($args, $actingId);
                break;
            default:
                $result = $g::err('unknown_op', 'op must be search, details, read or write.');
        }
        $audit = ['op' => $op, 'route' => is_string($args['route'] ?? null) ? substr($args['route'], 0, 120) : ''];
        return $this->ok($result, (int) (microtime(true) * 1000) - $start, null, 'api', $audit);
    }

    public function handleAbilityRun(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        // Mutations are opt-in per call. The backend's wp-introspect MCP never
        // sends the flag, so its auto-approved tools stay read-only; the site
        // MCP sends it after checking the token's scope against the ability.
        $policy = filter_var($args['allow_mutations'] ?? false, FILTER_VALIDATE_BOOLEAN)
            ? AbilitiesBridge::POLICY_MUTATE
            : AbilitiesBridge::POLICY_READONLY;

        // A named WordPress user behind the session runs the ability as
        // themselves, so the plugin's own permission callback applies their
        // role: an Editor can build a page and cannot change kit-wide styles.
        $acting = $this->actingUser($request);
        if (is_wp_error($acting)) {
            return $this->abilityError($acting, 'ability-run', $args, $start);
        }

        $payload = (new AbilitiesBridge())->run(
            is_string($args['name'] ?? null) ? $args['name'] : '',
            $args['input'] ?? null,
            $policy,
            $acting instanceof \WP_User ? (int) $acting->ID : null
        );
        if (is_wp_error($payload)) {
            return $this->abilityError($payload, 'ability-run', $args, $start);
        }

        return $this->ok($payload, (int) (microtime(true) * 1000) - $start, null, 'ability-run', $args);
    }

    /**
     * The WordPress user a backend session is acting for, by the same contract
     * as RouteCapabilityGate: no X-WPCursor-Acting-User-Id means an owner or
     * automation session (the key's full trust, null); a header that resolves
     * is that user; a header that does not resolve is refused, never trusted.
     *
     * @return \WP_User|\WP_Error|null
     */
    private function actingUser(\WP_REST_Request $request)
    {
        $header = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
        if ($header === null || $header === '') {
            return null;
        }
        $user = ctype_digit((string) $header) ? get_userdata((int) $header) : false;
        if ($user instanceof \WP_User) {
            return $user;
        }

        return new \WP_Error(
            \WPOS\Core\LegacyProtocol::ERR_CAPABILITY_DENIED,
            __("We couldn't verify your WordPress account for this action. Please sign out and back in, or contact your admin if this continues.", 'ai-agent-for-wpos'),
            ['status' => 403, 'reason' => 'acting_user_unresolved']
        );
    }

    private function abilityError(\WP_Error $error, string $endpoint, array $args, int $start): \WP_REST_Response
    {
        $data = (array) $error->get_error_data();

        return $this->error(
            (int) ($data['status'] ?? 500),
            (string) $error->get_error_code(),
            $error->get_error_message(),
            isset($data['reason']) ? (string) $data['reason'] : null,
            $endpoint,
            $args,
            (int) (microtime(true) * 1000) - $start
        );
    }

    // ---------------------------------------------------------------------
    // diagnostics
    // ---------------------------------------------------------------------

    public function handleDiagnostics(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;
        $start = (int) (microtime(true) * 1000);

        // ---- wp ----
        $abspath = defined('ABSPATH') ? rtrim(ABSPATH, '/\\') : '';
        $wpContentDir = defined('WP_CONTENT_DIR') ? rtrim(WP_CONTENT_DIR, '/\\') : '';

        $globalWpVer = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';

        $wp = [
            'version'             => $globalWpVer,
            'multisite'           => is_multisite(),
            'debug'               => defined('WP_DEBUG') && WP_DEBUG,
            'debug_log'           => defined('WP_DEBUG_LOG') && (bool) WP_DEBUG_LOG,
            'debug_display'       => defined('WP_DEBUG_DISPLAY') && (bool) WP_DEBUG_DISPLAY,
            'memory_limit'        => defined('WP_MEMORY_LIMIT') ? (string) WP_MEMORY_LIMIT : '',
            'max_execution_time'  => (int) \ini_get('max_execution_time'),
            'permalink_structure' => (string) get_option('permalink_structure', ''),
            'timezone'            => (string) wp_timezone_string(),
            'language'            => (string) get_locale(),
            'home_url'            => home_url('/'),
            'site_url'            => site_url('/'),
            'abspath'             => $abspath,
            'wp_content_dir'      => $wpContentDir,
        ];

        // ---- php ----
        $extensions = get_loaded_extensions();
        $extensions = array_map('strtolower', $extensions);
        sort($extensions);

        $php = [
            'version'             => PHP_VERSION,
            'sapi'                => PHP_SAPI,
            'memory_limit'        => (string) \ini_get('memory_limit'),
            'max_execution_time'  => (int) \ini_get('max_execution_time'),
            'upload_max_filesize' => (string) \ini_get('upload_max_filesize'),
            'post_max_size'       => (string) \ini_get('post_max_size'),
            'extensions'          => $extensions,
        ];

        // ---- db ----
        $serverVersion = (string) $wpdb->get_var('SELECT VERSION()');
        $isMariaDB = stripos($serverVersion, 'mariadb') !== false;
        $dbServer = $isMariaDB ? 'mariadb' : 'mysql';
        $dbCharset = (string) $wpdb->get_var("SELECT @@character_set_database");
        $dbCollate = (string) $wpdb->get_var("SELECT @@collation_database");

        $db = [
            'server'               => $dbServer,
            'version'              => $serverVersion,
            'charset'              => $dbCharset,
            'collate'              => $dbCollate,
            'prefix'               => $wpdb->prefix,
            // The READ ONLY transaction probe only matters for db-query
            // (introspect_sql). Free never probes, so it never writes the
            // wpos_introspect_db_* options.
            'introspect_supported' => Edition::allows('introspect_sql') ? DbCapability::isSupported() : false,
        ];

        // ---- theme ----
        $activeTheme = wp_get_theme();
        $themeData = null;
        if ($activeTheme instanceof \WP_Theme && $activeTheme->exists()) {
            $themeData = [
                'slug'    => $activeTheme->get_stylesheet(),
                'name'    => (string) $activeTheme->get('Name'),
                'version' => (string) $activeTheme->get('Version'),
                'path'    => $this->relativeToContent($activeTheme->get_stylesheet_directory()),
            ];
        }
        $parentTheme = null;
        $isChild = false;
        if ($activeTheme instanceof \WP_Theme && $activeTheme->parent()) {
            $parent = $activeTheme->parent();
            $parentTheme = [
                'slug'    => $parent->get_stylesheet(),
                'name'    => (string) $parent->get('Name'),
                'version' => (string) $parent->get('Version'),
                'path'    => $this->relativeToContent($parent->get_stylesheet_directory()),
            ];
            $isChild = true;
        }

        // ---- plugins ----
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = function_exists('get_plugins') ? get_plugins() : [];
        $activeSlugs = (array) get_option('active_plugins', []);

        $active = [];
        foreach ($activeSlugs as $slug) {
            if (isset($all[$slug])) {
                $active[] = [
                    'slug'    => $slug,
                    'name'    => (string) ($all[$slug]['Name'] ?? ''),
                    'version' => (string) ($all[$slug]['Version'] ?? ''),
                    'author'  => (string) ($all[$slug]['Author'] ?? ''),
                ];
            }
        }

        $muPlugins = [];
        if (function_exists('get_mu_plugins')) {
            foreach (get_mu_plugins() as $file => $data) {
                $muPlugins[] = [
                    'file' => (string) $file,
                    'name' => (string) ($data['Name'] ?? ''),
                ];
            }
        }

        $plugins = [
            'active'       => $active,
            'active_count' => count($active),
            'mu_plugins'   => $muPlugins,
        ];

        // ---- this plugin ----
        $pluginBlock = [
            'plugin_version'         => defined('WPOS_VERSION') ? (string) WPOS_VERSION : '',
            'react_settings_enabled' => defined('WPOS_REACT_SETTINGS') ? (bool) WPOS_REACT_SETTINGS : true,
            // Raw: this reports the site's configuration, not whether the
            // caller happens to hold an unlock session.
            'handoff_mode'           => Security::isHandoffModeRaw(),
            'site_id'                => (string) get_option('wpos_site_id', ''),
            'license_plan'           => (string) get_option('wpos_license_plan', ''),
        ];

        $payload = [
            'wp'       => $wp,
            'php'      => $php,
            'db'       => $db,
            'theme'    => [
                'active' => $themeData,
                'parent' => $parentTheme,
                'child'  => $isChild,
            ],
            'plugins'  => $plugins,
            LegacyProtocol::JSON_PLUGIN_BLOCK => $pluginBlock, // backend reads this key
        ];

        $tookMs = max(0, (int) (microtime(true) * 1000) - $start);
        return $this->ok($payload, $tookMs, null, 'diagnostics', []);
    }

    private function relativeToContent(string $abs): string
    {
        $abs = rtrim(str_replace('\\', '/', $abs), '/');
        $content = rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/');
        if (strpos($abs, $content) === 0) {
            return '/wp-content' . substr($abs, strlen($content));
        }
        return $abs;
    }

    // ---------------------------------------------------------------------
    // fs-list
    // ---------------------------------------------------------------------

    public function handleFsList(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        $path = isset($args['path']) ? (string) $args['path'] : '';
        $depth = isset($args['depth']) ? (int) $args['depth'] : 1;
        $includeHidden = !empty($args['include_hidden']);

        if ($path === '') {
            return $this->error(400, 'wpos_invalid_args', 'path is required', null, 'fs-list', $args, (int) (microtime(true) * 1000) - $start);
        }
        $depth = max(1, min(3, $depth));

        $resolved = $this->resolveSafePath($path);
        if (is_array($resolved) && isset($resolved['__error'])) {
            return $this->error(
                $resolved['status'],
                $resolved['code'],
                $resolved['message'],
                $resolved['reason'] ?? null,
                'fs-list',
                $args,
                (int) (microtime(true) * 1000) - $start
            );
        }
        $absPath = $resolved;

        if (!is_dir($absPath)) {
            return $this->error(400, 'wpos_invalid_args', 'path is not a directory', 'not_a_directory', 'fs-list', $args, (int) (microtime(true) * 1000) - $start);
        }

        $entryCount = 0;
        $truncated = false;
        $entries = $this->scanDirectory($absPath, $depth, $includeHidden, $entryCount, $truncated);

        $payload = [
            'path'    => $path,
            'entries' => $entries,
            'truncated' => $truncated,
        ];
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $payload['abs_path'] = $absPath;
        }

        $tookMs = max(0, (int) (microtime(true) * 1000) - $start);
        return $this->ok($payload, $tookMs, null, 'fs-list', $args);
    }

    /**
     * Recursively scan a directory, respecting depth & entry cap.
     * Updates $count and sets $truncated by reference.
     *
     * @return array<int,array<string,mixed>>
     */
    private function scanDirectory(string $abs, int $depth, bool $includeHidden, int &$count, bool &$truncated): array
    {
        $out = [];
        if ($truncated) {
            return $out;
        }
        $handle = @opendir($abs);
        if ($handle === false) {
            return $out;
        }

        $items = [];
        while (false !== ($name = readdir($handle))) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (!$includeHidden && strpos($name, '.') === 0) {
                continue;
            }
            $items[] = $name;
        }
        closedir($handle);
        sort($items, SORT_STRING);

        foreach ($items as $name) {
            if ($count >= self::FS_LIST_MAX_ENTRIES) {
                $truncated = true;
                break;
            }
            $child = $abs . DIRECTORY_SEPARATOR . $name;

            // Per-entry deny check on the absolute path.
            $denyReason = $this->matchesDenyList($child);
            if ($denyReason !== null) {
                continue; // silently skip denied entries
            }

            $isDir = is_dir($child);
            $mtime = @filemtime($child);
            $entry = [
                'name'  => $name,
                'type'  => $isDir ? 'dir' : 'file',
                'size'  => $isDir ? null : @filesize($child),
                'mtime' => $mtime ? gmdate('Y-m-d\TH:i:s\Z', $mtime) : null,
            ];
            $count++;

            if ($isDir && $depth > 1) {
                $entry['entries'] = $this->scanDirectory($child, $depth - 1, $includeHidden, $count, $truncated);
            }
            $out[] = $entry;
        }
        return $out;
    }

    // ---------------------------------------------------------------------
    // fs-read
    // ---------------------------------------------------------------------

    public function handleFsRead(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        $path = isset($args['path']) ? (string) $args['path'] : '';
        $offset = isset($args['offset']) ? max(0, (int) $args['offset']) : 0;
        $length = isset($args['length']) ? (int) $args['length'] : self::FS_READ_DEFAULT_BYTES;
        $length = max(1, min(self::FS_READ_MAX_BYTES, $length));

        if ($path === '') {
            return $this->error(400, 'wpos_invalid_args', 'path is required', null, 'fs-read', $args, (int) (microtime(true) * 1000) - $start);
        }

        $resolved = $this->resolveSafePath($path);
        if (is_array($resolved) && isset($resolved['__error'])) {
            return $this->error(
                $resolved['status'],
                $resolved['code'],
                $resolved['message'],
                $resolved['reason'] ?? null,
                'fs-read',
                $args,
                (int) (microtime(true) * 1000) - $start
            );
        }
        $absPath = $resolved;

        if (!is_file($absPath)) {
            return $this->error(400, 'wpos_invalid_args', 'path is not a regular file', 'not_a_file', 'fs-read', $args, (int) (microtime(true) * 1000) - $start);
        }

        $size = (int) @filesize($absPath);
        $mtime = @filemtime($absPath);

        $fh = @fopen($absPath, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads a bounded byte range of a large log/file; WP_Filesystem has no ranged read
        if ($fh === false) {
            return $this->error(500, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_ERROR, 'failed to open file', null, 'fs-read', $args, (int) (microtime(true) * 1000) - $start);
        }
        if ($offset > 0) {
            @fseek($fh, $offset);
        }
        $content = (string) @fread($fh, $length); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads a bounded byte range of a large log/file; WP_Filesystem has no ranged read
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reads a bounded byte range of a large log/file; WP_Filesystem has no ranged read

        // Binary detection — NUL byte in first 8KB.
        $sniff = substr($content, 0, 8192);
        $isBinary = strpos($sniff, "\0") !== false;

        if ($isBinary) {
            $payloadContent = base64_encode($content);
            $encoding = 'binary';
        } else {
            $payloadContent = $content;
            $encoding = 'utf-8';
        }

        $truncated = ($offset + strlen($content)) < $size;

        $payload = [
            'path'      => $path,
            'size'      => $size,
            'mtime'     => $mtime ? gmdate('Y-m-d\TH:i:s\Z', $mtime) : null,
            'encoding'  => $encoding,
            'content'   => $payloadContent,
            'truncated' => $truncated,
        ];

        $tookMs = max(0, (int) (microtime(true) * 1000) - $start);
        return $this->ok($payload, $tookMs, null, 'fs-read', $args);
    }

    // ---------------------------------------------------------------------
    // Path safety (Appendix A)
    // ---------------------------------------------------------------------

    /**
     * Resolve a user-supplied path relative to WP_CONTENT_DIR with full safety:
     * - rejects null bytes, backslashes, non-ASCII control chars
     * - rejects leading "/" or ".." traversal
     * - realpath() containment check (symlink escape blocked)
     * - deny-list (wp-config, .env, secrets, backups, etc.)
     *
     * @return string|array Returns absolute path on success, or an error-shape array.
     */
    private function resolveSafePath(string $path)
    {
        // Reject null bytes / backslashes / control chars.
        if ($path === '' || strpos($path, "\0") !== false || strpos($path, '\\') !== false) {
            return $this->pathError('path_invalid', 'path contains invalid characters', 403);
        }
        for ($i = 0, $len = strlen($path); $i < $len; $i++) {
            $c = ord($path[$i]);
            if ($c < 0x20 && $c !== 0x09) {
                return $this->pathError('path_invalid', 'path contains control characters', 403);
            }
            if ($c > 0x7E) {
                // Non-ASCII — be conservative.
                return $this->pathError('path_invalid', 'path contains non-ASCII characters', 403);
            }
        }

        // Reject leading "/".
        if (strpos($path, '/') === 0) {
            return $this->pathError('path_invalid', 'path must be relative to WP_CONTENT_DIR', 403);
        }

        // Reject any ".." segment.
        $segments = explode('/', $path);
        foreach ($segments as $seg) {
            if ($seg === '..') {
                return $this->pathError('path_invalid', 'path may not contain .. segments', 403);
            }
        }

        $contentDir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : '';
        if ($contentDir === '') {
            return $this->pathError('host_unsupported', 'WP_CONTENT_DIR is not defined', 500);
        }
        $contentReal = realpath($contentDir);
        if ($contentReal === false) {
            return $this->pathError('host_unsupported', 'WP_CONTENT_DIR is not resolvable', 500);
        }

        $contentBase = rtrim($contentReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $abs = realpath($contentBase . ltrim($path, '/'));

        // The root here IS wp-content, but callers reason in ABSPATH terms and
        // send "wp-content/plugins" — which resolved to
        // wp-content/wp-content/plugins and came back as a bare "path does not
        // exist". Retry once without the redundant prefix. The literal path is
        // tried first, so a site that genuinely has a nested wp-content
        // directory stays reachable.
        if ($abs === false && strpos($path, 'wp-content/') === 0) {
            $stripped = preg_replace('#^wp-content/+#', '', $path);
            if ($stripped !== '' && $stripped !== null) {
                $abs = realpath($contentBase . $stripped);
            }
        }

        if ($abs === false) {
            return $this->pathError(
                'not_found',
                'path does not exist. Paths are relative to WP_CONTENT_DIR (wp-content/), '
                    . 'so use "plugins/woocommerce", not "wp-content/plugins/woocommerce" or an absolute path',
                404
            );
        }

        // Containment check (defeats symlink escapes).
        $contentPrefix = rtrim($contentReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($abs !== rtrim($contentReal, DIRECTORY_SEPARATOR) && strpos($abs, $contentPrefix) !== 0) {
            return $this->pathError('path_outside_wp_content', 'path resolves outside WP_CONTENT_DIR', 403);
        }

        // Deny-list (Appendix A).
        $denyReason = $this->matchesDenyList($abs);
        if ($denyReason !== null) {
            return $this->pathError('denied_pattern', 'path matches deny pattern: ' . $denyReason, 403);
        }

        return $abs;
    }

    private function pathError(string $reason, string $message, int $status): array
    {
        $code = $status === 404 ? \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_NOT_FOUND : \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_DENIED;
        return [
            '__error' => true,
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'reason' => $reason,
        ];
    }

    /**
     * Check absolute path against deny-list. Returns reason name or null.
     */
    private function matchesDenyList(string $absPath): ?string
    {
        $lower = strtolower(str_replace('\\', '/', $absPath));
        $base = basename($absPath);
        $baseLower = strtolower($base);

        // wp-config*.php (defense in depth)
        if (preg_match('/wp-config[^\/]*\.php$/i', $absPath)) {
            return 'wp-config';
        }

        // .env*, .git, .svn, .hg
        if ($baseLower === '.env' || strpos($baseLower, '.env.') === 0) {
            return 'dotenv';
        }
        if (preg_match('#(?:^|/)(?:\.git|\.svn|\.hg)(?:/|$)#', $lower)) {
            return 'vcs';
        }

        // Cert / key files
        if (preg_match('/\.(key|pem|crt|p12|pfx)$/i', $baseLower)) {
            return 'cert_key';
        }

        // auth.json, credentials*, secrets*
        if ($baseLower === 'auth.json' || strpos($baseLower, 'credentials') === 0 || strpos($baseLower, 'secrets') === 0) {
            return 'credentials';
        }

        // DB dumps
        if (preg_match('/\.(sql|sqlite|db)$/i', $baseLower)) {
            return 'db_dump';
        }

        // uploads/private/
        if (strpos($lower, '/uploads/private/') !== false) {
            return 'uploads_private';
        }

        // backups
        if (strpos($lower, '/backups/') !== false) {
            return 'backups';
        }
        if (preg_match('/\.bak$/i', $baseLower)) {
            return 'backups';
        }
        if (preg_match('/backup.*\.(zip|tar(\.(gz|bz2|xz))?)$/i', $baseLower)) {
            return 'backups';
        }

        // The sandbox mu-plugins the backend writes (LegacyProtocol).
        if (preg_match('#/mu-plugins/' . preg_quote(LegacyProtocol::SANDBOX_MU_PLUGIN_PREFIX, '#') . '[^/]+#', $lower)) {
            return 'wpos_sandbox';
        }

        // Extensible: filter `wpos_introspect_denied_paths` returns
        // an array of additional glob patterns.
        $extra = apply_filters('wpos_introspect_denied_paths', []);
        if (is_array($extra)) {
            foreach ($extra as $pattern) {
                if (!is_string($pattern) || $pattern === '') {
                    continue;
                }
                if (fnmatch($pattern, $absPath) || fnmatch($pattern, $lower)) {
                    // Allow override filter to re-allow specific paths.
                    $allowOverride = apply_filters('wpos_introspect_allowed_path_override', false, $absPath, $pattern);
                    if (!$allowOverride) {
                        return 'filter_denied';
                    }
                }
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // db-schema
    // ---------------------------------------------------------------------

    public function handleDbSchema(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        if (!$this->dbSupported()) {
            return $this->error(403, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_DENIED, 'database host does not support read-only introspection', 'host_unsupported', 'db-schema', $args, (int) (microtime(true) * 1000) - $start);
        }

        global $wpdb;
        $table = $args['table'] ?? null;

        // List mode
        if ($table === null || $table === '') {
            $likePrefix = $wpdb->esc_like($wpdb->prefix) . '%';
            $dbName = (string) $wpdb->get_var('SELECT DATABASE()');

            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH AS size_bytes, ENGINE, TABLE_COLLATION
                     FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s",
                    $dbName,
                    $likePrefix
                ),
                ARRAY_A
            );

            $tables = [];
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $tables[] = [
                        'name'       => (string) ($r['TABLE_NAME'] ?? ''),
                        'rows'       => (int) ($r['TABLE_ROWS'] ?? 0),
                        'size_bytes' => (int) ($r['size_bytes'] ?? 0),
                        'engine'     => (string) ($r['ENGINE'] ?? ''),
                        'collation'  => (string) ($r['TABLE_COLLATION'] ?? ''),
                    ];
                }
            }

            $payload = [
                'prefix' => $wpdb->prefix,
                'tables' => $tables,
            ];
            $tookMs = max(0, (int) (microtime(true) * 1000) - $start);
            return $this->ok($payload, $tookMs, null, 'db-schema', $args);
        }

        // Single-table mode
        $table = (string) $table;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return $this->error(400, 'wpos_invalid_args', 'invalid table name', 'invalid_table_name', 'db-schema', $args, (int) (microtime(true) * 1000) - $start);
        }
        if (strpos($table, $wpdb->prefix) !== 0) {
            return $this->error(400, 'wpos_invalid_args', 'table must start with $wpdb->prefix', 'invalid_table_name', 'db-schema', $args, (int) (microtime(true) * 1000) - $start);
        }

        // Existence check
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if ($exists !== $table) {
            return $this->error(404, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_NOT_FOUND, 'table not found', 'table_not_found', 'db-schema', $args, (int) (microtime(true) * 1000) - $start);
        }

        $dbName = (string) $wpdb->get_var('SELECT DATABASE()');
        $tableInfo = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT TABLE_ROWS, ENGINE, TABLE_COLLATION
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
                $dbName,
                $table
            ),
            ARRAY_A
        );

        // Columns
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $cols = $wpdb->get_results("SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A);
        $columns = [];
        if (is_array($cols)) {
            foreach ($cols as $c) {
                $columns[] = [
                    'name'     => (string) ($c['Field'] ?? ''),
                    'type'     => (string) ($c['Type'] ?? ''),
                    'nullable' => strtoupper((string) ($c['Null'] ?? 'NO')) === 'YES',
                    'default'  => $c['Default'] ?? null,
                    'key'      => (string) ($c['Key'] ?? ''),
                    'extra'    => (string) ($c['Extra'] ?? ''),
                ];
            }
        }

        // Indexes
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $idxRows = $wpdb->get_results("SHOW INDEX FROM `{$table}`", ARRAY_A);
        $indexMap = [];
        if (is_array($idxRows)) {
            foreach ($idxRows as $r) {
                $name = (string) ($r['Key_name'] ?? '');
                if (!isset($indexMap[$name])) {
                    $indexMap[$name] = [
                        'name'    => $name,
                        'columns' => [],
                        'unique'  => ((int) ($r['Non_unique'] ?? 1)) === 0,
                    ];
                }
                $col = (string) ($r['Column_name'] ?? '');
                if (!empty($r['Sub_part'])) {
                    $col .= '(' . (int) $r['Sub_part'] . ')';
                }
                $indexMap[$name]['columns'][] = $col;
            }
        }
        $indexes = array_values($indexMap);

        $payload = [
            'name'      => $table,
            'rows'      => (int) ($tableInfo['TABLE_ROWS'] ?? 0),
            'engine'    => (string) ($tableInfo['ENGINE'] ?? ''),
            'collation' => (string) ($tableInfo['TABLE_COLLATION'] ?? ''),
            'columns'   => $columns,
            'indexes'   => $indexes,
        ];

        $tookMs = max(0, (int) (microtime(true) * 1000) - $start);
        return $this->ok($payload, $tookMs, null, 'db-schema', $args);
    }

    protected function dbSupported(): bool
    {
        // db-schema reads information_schema with plain SELECTs and opens no
        // transaction, so it does not need the READ ONLY probe. Without
        // introspect_sql (free) skip the probe and its wpos_introspect_db_*
        // options entirely.
        if (!Edition::allows('introspect_sql')) {
            return true;
        }
        return DbCapability::isSupported();
    }

    // ---------------------------------------------------------------------
    // log-tail
    // ---------------------------------------------------------------------

    public function handleLogTail(\WP_REST_Request $request): \WP_REST_Response
    {
        $start = (int) (microtime(true) * 1000);
        $args = $this->readJsonBody($request);

        $source = isset($args['source']) ? (string) $args['source'] : '';
        $lines = isset($args['lines']) ? (int) $args['lines'] : self::LOG_TAIL_DEFAULT_LINES;
        $grep = isset($args['grep']) && is_string($args['grep']) ? substr($args['grep'], 0, 100) : null;

        if (!in_array($source, ['debug', 'php_error'], true)) {
            return $this->error(400, 'wpos_invalid_args', 'source must be "debug" or "php_error"', null, 'log-tail', $args, (int) (microtime(true) * 1000) - $start);
        }
        $lines = max(1, min(self::LOG_TAIL_MAX_LINES, $lines));

        // Resolve path
        $absPath = null;
        $relPath = null;

        if ($source === 'debug') {
            if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
                return $this->error(404, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_NOT_FOUND, 'debug log is not enabled', 'log_not_enabled', 'log-tail', $args, (int) (microtime(true) * 1000) - $start);
            }

            // WP_DEBUG_LOG can be true (default location), or a custom path string.
            if (is_string(WP_DEBUG_LOG) && WP_DEBUG_LOG !== '') {
                $candidate = WP_DEBUG_LOG;
            } else {
                $candidate = rtrim(WP_CONTENT_DIR, '/\\') . '/debug.log';
            }
            $absPath = realpath($candidate);
            if ($absPath === false) {
                return $this->error(404, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_NOT_FOUND, 'debug log file not found', 'log_not_enabled', 'log-tail', $args, (int) (microtime(true) * 1000) - $start);
            }
            $relPath = $this->relativeToContent($absPath);
        } else {
            // php_error
            $candidate = (string) \ini_get('error_log');
            if ($candidate === '') {
                return $this->error(404, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_NOT_FOUND, 'php error_log is not configured', 'log_not_enabled', 'log-tail', $args, (int) (microtime(true) * 1000) - $start);
            }
            $absPath = realpath($candidate);
            if ($absPath === false) {
                return $this->error(404, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_NOT_FOUND, 'php error_log file not found', 'log_not_enabled', 'log-tail', $args, (int) (microtime(true) * 1000) - $start);
            }
            $abspathReal = realpath(ABSPATH);
            if ($abspathReal === false || strpos($absPath, rtrim($abspathReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0) {
                return $this->error(403, \WPOS\Core\LegacyProtocol::ERR_INTROSPECT_DENIED, 'php error_log resolves outside ABSPATH', 'log_outside_abspath', 'log-tail', $args, (int) (microtime(true) * 1000) - $start);
            }
            $relPath = $absPath; // outside wp-content, return absolute
            if ($abspathReal !== false && strpos($absPath, $abspathReal) === 0) {
                $relPath = substr($absPath, strlen(rtrim($abspathReal, DIRECTORY_SEPARATOR)));
            }
        }

        // Read tail
        [$content, $totalLines, $returnedLines] = $this->readTail($absPath, $lines, $grep);

        $payload = [
            'source'              => $source,
            'path'                => $relPath,
            'total_lines_in_file' => $totalLines,
            'returned_lines'      => $returnedLines,
            'content'             => $content,
        ];

        $tookMs = max(0, (int) (microtime(true) * 1000) - $start);
        return $this->ok($payload, $tookMs, null, 'log-tail', $args);
    }

    /**
     * Read the tail N lines of a file, optionally grep-filtered.
     * Caps file read to last 50MB.
     *
     * @return array{0:string,1:int,2:int}  [content, total_lines_in_file, returned_lines]
     */
    private function readTail(string $path, int $lines, ?string $grep): array
    {
        $size = (int) @filesize($path);
        $start = max(0, $size - self::LOG_TAIL_MAX_BYTES);

        $fh = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads a bounded byte range of a large log/file; WP_Filesystem has no ranged read
        if ($fh === false) {
            return ['', 0, 0];
        }
        if ($start > 0) {
            @fseek($fh, $start);
            // discard partial first line
            @fgets($fh);
        }

        // Count total lines by streaming (cheap up to 50MB tail)
        $totalLines = 0;
        $buffer = [];
        while (($line = fgets($fh)) !== false) {
            $totalLines++;
            if ($grep !== null && $grep !== '') {
                if (strpos($line, $grep) === false) {
                    continue;
                }
            }
            $buffer[] = $line;
            if (count($buffer) > $lines) {
                array_shift($buffer);
            }
        }
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reads a bounded byte range of a large log/file; WP_Filesystem has no ranged read

        $content = implode('', $buffer);
        return [$content, $totalLines, count($buffer)];
    }
}
