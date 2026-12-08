<?php
/**
 * ACF MCP HTTP Endpoint for WordPress REST API
 *
 * Provides MCP access to ACF operations through WordPress REST API.
 *
 * Only the WPOS backend calls it (its own MCP key or a signed request token):
 * the backend's chat agent mounts it as its "wpcursor-acf" MCP server. There
 * is no third-party client path. In the free (WordPress.org) edition, where
 * `acf_mcp` is off, the endpoint stays for that agent but the plugin-side
 * per-call credit metering (consume-credit) is skipped.
 *
 * @package WPOS\AcfMcp
 */

namespace WPOS\AcfMcp;

defined('ABSPATH') || exit;

use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Log\LoggerInterface;
use WPOS\Chat\Security;
use WPOS\Chat\Settings;
use WPOS\Core\Edition;

/**
 * Handles ACF MCP requests via WordPress REST API
 */
class AcfHttpEndpoint
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;
    private const ROUTE = '/acf-mcp';

    private ?LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * Register the REST API route.
     * Note: This should be called from within rest_api_init action.
     */
    public function register(): void
    {
        // If we're already in rest_api_init context, register directly
        if (did_action('rest_api_init')) {
            $this->registerRoute();
        } else {
            add_action('rest_api_init', [$this, 'registerRoute']);
        }
    }

    /**
     * Register the ACF MCP route.
     */
    public function registerRoute(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            [
                'methods' => ['GET', 'POST', 'DELETE', 'OPTIONS'],
                'callback' => [$this, 'handleRequest'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);
    }

    /**
     * Check if the request is authorized.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        // Rate limiting
        if (!$this->checkRateLimit()) {
            if ($this->logger) {
                $this->logger->warning('ACF MCP rate limit exceeded', [
                    'ip' => Security::getClientIp(),
                    'method' => $request->get_method()
                ]);
            }
            return false;
        }

        // OPTIONS requests for CORS preflight
        if ($request->get_method() === 'OPTIONS') {
            if (!Security::hasValidLicense()) {
                return false;
            }

            // SECURITY: Verify domain lock for OPTIONS
            $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                if ($this->logger) {
                    $this->logger->warning('ACF MCP OPTIONS denied: Domain lock failed', [
                        'code' => $domainCheck['code'],
                        'ip' => Security::getClientIp(),
                    ]);
                }
                return false;
            }

            return true;
        }

        // SECURITY: ALL ACF MCP operations require valid license
        if (!Security::hasValidLicense()) {
            if ($this->logger) {
                $this->logger->warning('ACF MCP access denied: No valid license');
            }
            return false;
        }

        // SECURITY: DOMAIN LOCK - Critical for ACF MCP endpoints
        $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domainCheck['valid']) {
            Security::logEvent('domain_lock_blocked_acf_mcp', [
                'code' => $domainCheck['code'],
                'ip' => Security::getClientIp(),
                'method' => $request->get_method(),
            ]);

            if ($this->logger) {
                $this->logger->warning('ACF MCP access denied: Domain lock failed', [
                    'code' => $domainCheck['code'],
                    'message' => $domainCheck['message'],
                ]);
            }

            return false;
        }

        // Check for signed request token (preferred)
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            if ($this->verifyRequestToken($requestToken)) {
                return true;
            }
            if ($this->logger) {
                $this->logger->warning('ACF MCP access denied: Invalid request token');
            }
            return false;
        }

        // Check for API key (legacy)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (empty($apiKey)) {
            if ($this->logger) {
                $this->logger->warning('ACF MCP access denied: No authorization provided');
            }
            return false;
        }

        $storedKey = Security::getMcpApiKey();
        if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
            return true;
        }

        if ($this->logger) {
            $this->logger->warning('ACF MCP access denied: Invalid API key');
        }
        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /**
     * Check rate limit (100 requests per minute per IP).
     */
    private function checkRateLimit(): bool
    {
        $ip = Security::getClientIp();
        $key = 'wpos_acf_mcp_ratelimit_' . md5($ip);

        $data = get_transient($key);
        $now = time();

        if ($data === false) {
            set_transient($key, ['count' => 1, 'window_start' => $now], 120);
            return true;
        }

        if ($now - $data['window_start'] > 60) {
            set_transient($key, ['count' => 1, 'window_start' => $now], 120);
            return true;
        }

        $data['count']++;
        set_transient($key, $data, 120);

        return $data['count'] <= 100;
    }

    /**
     * Verify signed request token from backend.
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
            if ($this->logger) {
                $this->logger->error('ACF MCP token verification error: ' . $e->getMessage());
            }
            return false;
        }
    }

    /**
     * Get allowed CORS origin.
     */
    private function getAllowedCorsOrigin(): string
    {
        $apiUrl = Settings::getApiUrl();
        $parsed = wp_parse_url($apiUrl);

        if ($parsed && isset($parsed['scheme'], $parsed['host'])) {
            $origin = $parsed['scheme'] . '://' . $parsed['host'];
            if (isset($parsed['port'])) {
                $origin .= ':' . $parsed['port'];
            }
            return $origin;
        }

        return $apiUrl;
    }

    /**
     * Handle the ACF MCP request.
     */
    public function handleRequest(\WP_REST_Request $wpRequest): \WP_REST_Response
    {
        try {
            // Check if ACF is available
            if (!AcfMcpServer::isAcfAvailable()) {
                return new \WP_REST_Response([
                    'error' => 'Advanced Custom Fields (ACF) plugin is not active.',
                    'code' => 'acf_not_active',
                ], 503);
            }

            // Verify and consume credit for tool calls
            $creditResult = $this->verifyAndConsumeCredit($wpRequest);
            if (is_wp_error($creditResult)) {
                return new \WP_REST_Response([
                    'error' => $creditResult->get_error_message(),
                    'code' => 'insufficient_credits',
                ], 402);
            }

            // Create PSR-7 request
            $psr17Factory = new Psr17Factory();
            $creator = new ServerRequestCreator(
                $psr17Factory,
                $psr17Factory,
                $psr17Factory,
                $psr17Factory
            );

            $psrRequest = $creator->fromGlobals();

            // Get the MCP server
            $server = AcfMcpServer::getInstance($this->logger);

            // Create the HTTP transport
            $transport = new StreamableHttpTransport(
                request: $psrRequest,
                responseFactory: $psr17Factory,
                streamFactory: $psr17Factory,
                corsHeaders: [
                    'Access-Control-Allow-Origin' => $this->getAllowedCorsOrigin(),
                    'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Content-Type, Mcp-Session-Id, Mcp-Protocol-Version, X-MCP-API-Key, ' . \WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN . ', Authorization',
                    'Access-Control-Expose-Headers' => 'Mcp-Session-Id',
                    'Access-Control-Allow-Credentials' => 'true',
                ],
                logger: $this->logger
            );

            // Run the server
            $psrResponse = $server->run($transport);

            // Convert response
            $body = (string) $psrResponse->getBody();
            $data = json_decode($body) ?? $body;

            $wpResponse = new \WP_REST_Response($data, $psrResponse->getStatusCode());

            // Copy headers
            foreach ($psrResponse->getHeaders() as $name => $values) {
                foreach ($values as $value) {
                    $wpResponse->header($name, $value);
                }
            }

            return $wpResponse;

        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->error('ACF MCP HTTP error: ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }

            return new \WP_REST_Response([
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Verify and consume credit for tool calls.
     * Uses optimistic approach: check cache first, verify async when possible.
     */
    private function verifyAndConsumeCredit(\WP_REST_Request $request)
    {
        // Free edition: no plugin-side metering of the backend's own agent.
        if (!Edition::allows('acf_mcp')) {
            return true;
        }

        if ($request->get_method() !== 'POST') {
            return true;
        }

        $body = $request->get_body();
        if (empty($body)) {
            return true;
        }

        $data = json_decode($body, true);
        if (!$data || !isset($data['method'])) {
            return true;
        }

        // Only tool calls consume credits
        if ($data['method'] !== 'tools/call') {
            return true;
        }

        $toolName = $data['params']['name'] ?? 'unknown';

        // OPTIMISTIC APPROACH: Check cached credits first for fast path
        $cached = get_transient('wpos_acf_credit_cache');
        if ($cached !== false && isset($cached['balance'])) {
            $age = time() - ($cached['timestamp'] ?? 0);

            // If cache is fresh (< 2 minutes) and has credits, use it immediately
            if ($age < 120 && $cached['balance'] > 0) {
                // Decrement cached balance optimistically
                $cached['balance'] = max(0, $cached['balance'] - 1);
                set_transient('wpos_acf_credit_cache', $cached, 600);

                // Fire async credit consumption (non-blocking)
                $this->consumeCreditAsync($toolName);

                return true;
            }

            // Cache shows 0 - always verify with backend (optimistic decrement may have
            // depleted cache faster than backend). Fall through to sync verification.
        }

        // No valid cache - must verify synchronously
        $result = $this->consumeCreditViaBackend($toolName);

        if ($result === false) {
            if ($this->logger) {
                $this->logger->warning('ACF MCP credit check failed', ['tool' => $toolName]);
            }
            return new \WP_Error(
                'insufficient_credits',
                __('You have run out of credits. Please upgrade your plan.', 'ai-agent-for-wpos'),
                ['status' => 402]
            );
        }

        return true;
    }

    /**
     * Consume credit asynchronously (fire-and-forget).
     * Used when we have valid cached credits.
     */
    private function consumeCreditAsync(string $toolName): void
    {
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return;
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = WPOS_API_URL;
        }

        $url = rtrim($apiUrl, '/') . '/api/mcp/consume-credit';

        // Non-blocking request with very short timeout
        // We don't wait for the response - credit is already decremented locally
        wp_remote_post($url, [
            'timeout' => 0.5, // 500ms - just fire and forget
            'blocking' => false, // Non-blocking!
            'headers' => [
                'Content-Type' => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE_ID => $siteId,
            ],
            'body' => wp_json_encode([
                'licenseKey' => $licenseKey,
                'siteId' => $siteId,
                'toolName' => $toolName,
                'endpoint' => 'acf-mcp',
                'async' => true, // Signal this is async consumption
            ]),
        ]);
    }

    /**
     * Consume credit via backend API.
     */
    private function consumeCreditViaBackend(string $toolName): bool
    {
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return false;
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = WPOS_API_URL;
        }

        $url = rtrim($apiUrl, '/') . '/api/mcp/consume-credit';

        $response = wp_remote_post($url, [
            'timeout' => 3, // Reduced from 10s - we have cache fallback
            'headers' => [
                'Content-Type' => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE_ID => $siteId,
            ],
            'body' => wp_json_encode([
                'licenseKey' => $licenseKey,
                'siteId' => $siteId,
                'toolName' => $toolName,
                'endpoint' => 'acf-mcp',
            ]),
        ]);

        if (is_wp_error($response)) {
            return $this->handleCreditCheckNetworkError($toolName);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code === 402) {
            $this->updateCreditCache(0);
            return false;
        }

        if ($code >= 200 && $code < 300) {
            $balance = $data['balance'] ?? 1;
            $this->updateCreditCache($balance);
            return true;
        }

        if ($code >= 500) {
            return $this->handleCreditCheckNetworkError($toolName);
        }

        return false;
    }

    /**
     * Handle network error with grace period.
     */
    private function handleCreditCheckNetworkError(string $toolName): bool
    {
        $cached = get_transient('wpos_acf_credit_cache');

        if (empty($cached)) {
            return false;
        }

        $age = time() - ($cached['timestamp'] ?? 0);
        if ($age > 300) { // 5 minute grace period
            return false;
        }

        $balance = $cached['balance'] ?? 0;
        if ($balance <= 0) {
            return false;
        }

        // Decrement local cache
        $cached['balance'] = max(0, $balance - 1);
        set_transient('wpos_acf_credit_cache', $cached, 300);

        if ($this->logger) {
            $this->logger->info('ACF MCP using cached credit (grace period)', [
                'tool' => $toolName,
                'balance' => $cached['balance'],
            ]);
        }

        return true;
    }

    /**
     * Update credit cache.
     */
    private function updateCreditCache(int $balance): void
    {
        set_transient('wpos_acf_credit_cache', [
            'balance' => $balance,
            'timestamp' => time(),
        ], 600);
    }

    /**
     * Get the endpoint URL.
     */
    public static function getEndpointUrl(): string
    {
        return rest_url(self::NAMESPACE . self::ROUTE);
    }
}
