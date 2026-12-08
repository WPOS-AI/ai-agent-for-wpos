<?php
/**
 * HTTP endpoint for the site MCP server: POST /wp-json/wpcursor-ewb/v1/mcp
 *
 * Streamable HTTP transport, bearer-token authenticated. An owner mints a
 * token in WPOS → Settings → AI Agents and pastes it into Claude Code, Cursor,
 * or whatever agent they run; that agent then drives the site through the
 * tools in src/SiteMcp/Tools.
 *
 * Three gates, in order, and all three must pass:
 *
 *   1. The site is licensed (Security::hasValidLicense + the domain lock),
 *      so an unlicensed install answers 401 and never discloses why.
 *   2. The caller holds a live token for THIS site (or the backend's MCP key),
 *      which decides the scope every tool call is checked against.
 *   3. Each tools/call that runs is billed one credit through the backend,
 *      which refuses when the account is inactive or out of credits — the
 *      live subscription check (MeteredCallToolHandler). That refusal is a
 *      JSON-RPC error so the agent can read it, not a bare HTTP status.
 *
 * Free (WordPress.org) edition, where `site_mcp` is off: the route stays,
 * because the WPOS backend itself uses it with the site's own MCP key (it
 * validates the key with an initialize call, and its fleet gateway reads
 * tools/list and runs tools/call here). What is stripped is the third-party
 * surface: owner-minted bearer tokens, the OAuth server (src/SiteMcp/OAuth),
 * the token admin API (McpAccessApi) and plugin-side metering (CreditMeter).
 * Only the backend's key is accepted, and no credit is billed by the plugin.
 * That key path is also how free users' own AI clients reach the site: they
 * connect to the hosted WPOS MCP server (<api>/api/connect/mcp), which forwards
 * here with X-WPOS-Scope and meters on WPOS's side (spec/wporg-free/FREE-MCP.md).
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;
use WPOS\Chat\Security;
use WPOS\Core\Edition;

final class SiteMcpEndpoint
{
    public const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;
    public const ROUTE = '/mcp';

    /** Master switch, so an owner can pause every agent without revoking tokens. */
    public const OPTION_ENABLED = 'wpos_site_mcp_enabled';

    /**
     * Whether the WPOS account owner's account-wide ("fleet") agents may work
     * on this site. On unless this site's own administrator switches it off:
     * an agency's client can shut the agency's agents out of their site
     * without disconnecting WPOS.
     */
    public const OPTION_FLEET_ALLOWED = 'wpos_site_mcp_fleet_allowed';

    /** Response header naming the scope this request actually ran with. */
    public const SCOPE_APPLIED_HEADER = 'X-WPOS-Scope-Applied';

    /** Scope asked for by X-WPOS-Scope on this request, once honoured. */
    private ?string $appliedScope = null;

    private const RATE_LIMIT_PER_MINUTE = 240;

    private ?LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger;
    }

    public function register(): void
    {
        if (did_action('rest_api_init')) {
            $this->registerRoute();
        } else {
            add_action('rest_api_init', [$this, 'registerRoute']);
        }
    }

    public function registerRoute(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            [
                'methods'             => ['GET', 'POST', 'DELETE', 'OPTIONS'],
                'callback'            => [$this, 'handleRequest'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);
    }

    /**
     * "Pause all agents" was pressed. Distinct from isEnabled() being false,
     * which is also the state of a site that simply never turned on its own
     * tokens: that site still takes account-wide agents; a paused one does not.
     */
    public static function explicitlyPaused(): bool
    {
        $stored = get_option(self::OPTION_ENABLED, null);
        return $stored !== null && $stored !== false && !(bool) $stored;
    }

    /** See OPTION_FLEET_ALLOWED. */
    public static function fleetAllowed(): bool
    {
        return get_option(self::OPTION_FLEET_ALLOWED, '1') !== '0';
    }

    /**
     * Off until the owner turns it on.
     *
     * The endpoint, and the public OAuth registration that comes with it, used
     * to be live on every site the moment the plugin updated. A surface that
     * can mint an administrator's token is opt-in: on when the owner said so,
     * or when they already connected an agent (a token exists), which is the
     * same decision made before the switch existed.
     */
    public static function isEnabled(): bool
    {
        $stored = get_option(self::OPTION_ENABLED, null);
        if ($stored !== null && $stored !== false) {
            return (bool) $stored;
        }

        foreach (AccessTokens::rows() as $row) {
            if (empty($row['revoked_at'])) {
                return true;
            }
        }

        return false;
    }

    public static function getEndpointUrl(): string
    {
        return rest_url(self::NAMESPACE . self::ROUTE);
    }

    /**
     * The permission ladder. Returns bool only — a refusal here says nothing
     * about WHY, on purpose, so an anonymous caller cannot learn whether the
     * site is licensed by probing this route.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        // This object serves every request in the process (tests, internal
        // dispatch), so nothing from an earlier request may be echoed.
        $this->appliedScope = null;

        if (!$this->withinRateLimit()) {
            Security::logEvent('site_mcp_rate_limited', ['ip' => Security::getClientIp()]);
            return false;
        }

        if ($request->get_method() === 'OPTIONS') {
            return true;
        }

        if (!Security::hasValidLicense()) {
            Security::logEvent('site_mcp_denied_unlicensed');
            return false;
        }

        $domain = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domain['valid']) {
            Security::logEvent('site_mcp_denied_domain_lock', ['code' => $domain['code'] ?? '']);
            return false;
        }

        // The backend's own key first. The WPOS backend validates a site's
        // credentials through this route and holds that key for every other
        // route anyway, so the owner's switch below is not about it: a site
        // that never opted in must still look healthy to its own backend.
        $apiKey = (string) $request->get_header('X-MCP-API-Key');
        if ($apiKey !== '' && self::bearerToken($request) === null) {
            $stored = Security::getMcpApiKey();
            if ($stored !== '' && hash_equals($stored, $apiKey)) {
                // The backend's fleet endpoint forwards an account token's
                // calls with this key and names the token's scope. The header
                // can only narrow the key's admin scope. Absent means the
                // backend's own agent (admin, as before); present but not a
                // scope we know means read, never admin: a mangled or
                // duplicated header must not widen anything.
                $scope = AccessTokens::SCOPE_ADMIN;
                $asked = $request->get_header('X-WPOS-Scope');
                if ($asked !== null) {
                    $asked = strtolower(trim((string) $asked));
                    $scope = in_array($asked, AccessTokens::SCOPES, true) ? $asked : AccessTokens::SCOPE_READ;
                    $this->appliedScope = $scope;
                }
                $caller = substr(sanitize_text_field((string) $request->get_header('X-WPOS-Caller')), 0, 64);
                if (str_starts_with($caller, 'fleet:') && (!self::fleetAllowed() || self::explicitlyPaused())) {
                    Security::logEvent('site_mcp_denied_fleet_off', ['caller' => $caller]);
                    $paused = self::explicitlyPaused();
                    return new \WP_Error(
                        'wpos_fleet_disabled',
                        $paused
                            ? 'This site\'s administrator has paused all agents on it. Ask the site administrator to contact WPOS support.'
                            : 'This site\'s administrator has blocked account-wide agents on it. Ask the site administrator to contact WPOS support.',
                        // A fixed reason the backend maps to its own sentence,
                        // so the agent never has to trust this site's wording.
                        ['status' => 403, 'reason' => $paused ? 'paused' : 'blocked']
                    );
                }
                RequestContext::set($scope, 'mcp_key', $caller !== '' ? 'WPOS backend (' . $caller . ')' : 'WPOS backend', 'mcp_key');
                return true;
            }
            Security::logEvent('site_mcp_denied_bad_mcp_key');
            return false;
        }

        // Everything below is the owner's own agents: tokens they minted and
        // OAuth connectors they approved. Off until they turn it on, and not
        // part of the free edition at all (third-party clients, metered).
        if (!Edition::allows('site_mcp')) {
            return false;
        }
        if (!self::isEnabled()) {
            return false;
        }

        // Owner-minted token, presented as a bearer.
        $bearer = self::bearerToken($request);
        if ($bearer !== null) {
            $row = AccessTokens::verify($bearer);
            if ($row === null) {
                Security::logEvent('site_mcp_denied_bad_token', ['prefix' => substr($bearer, 0, 15)]);
                return false;
            }
            RequestContext::set((string) $row['scope'], (string) $row['id'], (string) $row['name'], 'token', (int) ($row['created_by'] ?? 0));
            return true;
        }

        return false;
    }

    public function handleRequest(\WP_REST_Request $wpRequest): \WP_REST_Response
    {
        $psr17 = new Psr17Factory();

        try {
            $method = $wpRequest->get_method();

            // Billing happens inside the server, in MeteredCallToolHandler,
            // once the session is valid and the tool exists.
            $psrRequest = $this->toPsrRequest($wpRequest, $psr17);

            $transport = new StreamableHttpTransport(
                request: $psrRequest,
                responseFactory: $psr17,
                streamFactory: $psr17,
                corsHeaders: [
                    // Bearer tokens, no cookies: a browser-hosted agent may call
                    // from anywhere, and there is nothing ambient to steal.
                    'Access-Control-Allow-Origin'   => '*',
                    'Access-Control-Allow-Methods'  => 'GET, POST, DELETE, OPTIONS',
                    'Access-Control-Allow-Headers'  => 'Content-Type, Accept, Authorization, Mcp-Session-Id, Mcp-Protocol-Version, Last-Event-ID, X-MCP-API-Key',
                    'Access-Control-Expose-Headers' => 'Mcp-Session-Id',
                ],
                logger: $this->logger
            );

            $psrResponse = SiteMcpServer::create($this->logger)->run($transport);

            if (RequestContext::credential() === 'token' && $method === 'POST') {
                AccessTokens::touch(RequestContext::tokenId(), Security::getClientIp());
            }

            $raw = (string) $psrResponse->getBody();
            $decoded = $raw !== '' ? json_decode($raw) : null;
            $data = $decoded ?? ($raw === '' ? null : $raw);

            $wpResponse = new \WP_REST_Response($data, $psrResponse->getStatusCode());
            foreach ($psrResponse->getHeaders() as $name => $values) {
                foreach ($values as $value) {
                    $wpResponse->header($name, $value);
                }
            }
            // Proof for the backend that the scope it asked for was applied.
            // A plugin that predates X-WPOS-Scope never sends this, and the
            // backend refuses read/write tokens on a site that does not.
            if ($this->appliedScope !== null) {
                $wpResponse->header(self::SCOPE_APPLIED_HEADER, $this->appliedScope);
            }

            return $wpResponse;
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->error('Site MCP error: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
            }
            Security::logEventAlways('site_mcp_error', ['message' => $e->getMessage()]);

            return new \WP_REST_Response([
                'jsonrpc' => '2.0',
                'id'      => null,
                'error'   => ['code' => -32603, 'message' => 'Internal error: ' . $e->getMessage()],
            ], 500);
        } finally {
            RequestContext::clear();
        }
    }

    /**
     * Build the PSR-7 request from the WP_REST_Request rather than from PHP's
     * globals, so an in-process dispatch (the test harness, wp-cli) carries
     * the same body and headers the transport sees over HTTP.
     */
    private function toPsrRequest(\WP_REST_Request $wpRequest, Psr17Factory $psr17)
    {
        $psr = $psr17->createServerRequest($wpRequest->get_method(), self::getEndpointUrl());
        foreach ($wpRequest->get_headers() as $name => $values) {
            // WP lowercases and underscores header names; the transport wants
            // the wire form (Mcp-Session-Id), and PSR-7 matching is case-insensitive.
            $wire = str_replace('_', '-', (string) $name);
            foreach ((array) $values as $value) {
                $psr = $psr->withAddedHeader($wire, (string) $value);
            }
        }
        $body = (string) $wpRequest->get_body();
        if ($body !== '') {
            $psr = $psr->withBody($psr17->createStream($body));
        }
        return $psr;
    }


    private static function bearerToken(\WP_REST_Request $request): ?string
    {
        $header = (string) $request->get_header('Authorization');
        if ($header === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $header = (string) $_SERVER['HTTP_AUTHORIZATION'];
        }
        if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
            return $m[1];
        }
        // Some clients cannot set Authorization; accept the token as its own header too.
        $alt = (string) $request->get_header('X-WPOS-MCP-Token');
        return $alt !== '' ? $alt : null;
    }

    private function withinRateLimit(): bool
    {
        $key = 'wpos_site_mcp_rl_' . md5(Security::getClientIp());
        $data = get_transient($key);
        $now = time();

        if (!is_array($data) || $now - (int) ($data['window_start'] ?? 0) > 60) {
            set_transient($key, ['count' => 1, 'window_start' => $now], 120);
            return true;
        }

        $data['count'] = (int) $data['count'] + 1;
        set_transient($key, $data, 120);

        return $data['count'] <= self::RATE_LIMIT_PER_MINUTE;
    }
}
