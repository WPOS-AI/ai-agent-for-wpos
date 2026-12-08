<?php
/**
 * Optimization Dashboard REST Endpoints
 *
 * Aggregates performance, image optimization, and database health data.
 * PageSpeed data is fetched via the backend proxy and cached as transients.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Chat\Settings;

class OptimizationEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    public function __construct()
    {
    }

    public function register(): void
    {
        $this->registerRoutes();
    }

    public function registerRoutes(): void
    {
        // Aggregated dashboard data
        register_rest_route(self::NAMESPACE, '/optimization/dashboard', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getDashboard'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // PageSpeed: run test (POST) or get cached (GET)
        register_rest_route(self::NAMESPACE, '/optimization/pagespeed', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getCachedPageSpeed'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'runPageSpeedTest'],
                'permission_callback' => [$this, 'checkServicePermission'],
            ],
        ]);

        // Clear PageSpeed cache
        register_rest_route(self::NAMESPACE, '/optimization/pagespeed-cache', [
            'methods'             => 'DELETE',
            'callback'            => [$this, 'clearPageSpeedCache'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Permission callback for POST /optimization/pagespeed, the one route here
     * that calls the WPOS service. It keeps the licence + domain-lock gate,
     * then applies the normal authentication.
     */
    public function checkServicePermission(\WP_REST_Request $request)
    {
        if (!Security::hasValidLicense()) {
            return new \WP_Error(
                'license_required_ai',
                'PageSpeed tests run on the WPOS service and require a valid license.',
                ['status' => 402]
            );
        }

        $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domainCheck['valid']) {
            return new \WP_Error(
                'domain_lock_failed',
                $domainCheck['message'],
                ['status' => 403]
            );
        }

        return $this->checkPermission($request);
    }

    /**
     * Permission callback for the local routes (the dashboard, reading and
     * clearing the local PageSpeed cache). They never call the WPOS service,
     * so they are not licence-gated (WordPress.org guideline 5).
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
        } catch (\Exception $e) {
            return false;
        }
    }

    // ========================================================================
    // Dashboard aggregate
    // ========================================================================

    /**
     * GET /v2/optimization/dashboard — Aggregate stats from all sources.
     */
    public function getDashboard(\WP_REST_Request $request): \WP_REST_Response
    {
        $images = null;
        $database = null;

        try {
            $images = $this->getImageStats();
        } catch (\Exception $e) {
            $images = ['error' => 'Failed to load image stats'];
        }

        try {
            $database = $this->getDatabaseStats();
        } catch (\Exception $e) {
            $database = ['error' => 'Failed to load database stats'];
        }

        return new \WP_REST_Response([
            'images'    => $images,
            'database'  => $database,
            'pagespeed' => [
                'mobile'  => $this->getCachedResult('mobile'),
                'desktop' => $this->getCachedResult('desktop'),
            ],
        ], 200);
    }

    // ========================================================================
    // PageSpeed
    // ========================================================================

    /**
     * GET /v2/optimization/pagespeed — Return cached PageSpeed results.
     */
    public function getCachedPageSpeed(\WP_REST_Request $request): \WP_REST_Response
    {
        $strategy = $request->get_param('strategy') ?: 'mobile';
        $cached = $this->getCachedResult($strategy);

        if ($cached === null) {
            return new \WP_REST_Response([
                'cached'   => false,
                'strategy' => $strategy,
                'message'  => 'No cached result. Run a test first.',
            ], 200);
        }

        return new \WP_REST_Response([
            'cached'   => true,
            'strategy' => $strategy,
            'data'     => $cached,
        ], 200);
    }

    /**
     * POST /v2/optimization/pagespeed — Run a PageSpeed test via backend proxy.
     * Params: url (default home_url()), strategy (default mobile)
     */
    public function runPageSpeedTest(\WP_REST_Request $request): \WP_REST_Response
    {
        $url = $request->get_param('url') ?: home_url();
        $strategy = $request->get_param('strategy') ?: 'mobile';

        if (!in_array($strategy, ['mobile', 'desktop'], true)) {
            return new \WP_REST_Response(['error' => 'Strategy must be mobile or desktop'], 400);
        }

        // Rate limit: 1 test per strategy per 60 seconds
        $cooldownKey = 'wpos_ps_cooldown_' . $strategy;
        if (get_transient($cooldownKey)) {
            return new \WP_REST_Response([
                'error'   => 'Rate limited',
                'message' => 'Please wait at least 60 seconds between tests for the same strategy.',
            ], 429);
        }

        // Validate URL
        $url = esc_url_raw($url);
        if (empty($url)) {
            return new \WP_REST_Response(['error' => 'Invalid URL'], 400);
        }

        $result = $this->callBackendPageSpeed($url, $strategy);

        if (is_wp_error($result)) {
            $status = $result->get_error_data()['status'] ?? 502;
            return new \WP_REST_Response([
                'error'   => $result->get_error_code(),
                'message' => $result->get_error_message(),
            ], $status);
        }

        // Set cooldown only after successful call
        set_transient($cooldownKey, 1, 60);

        // Cache as transient (1 hour)
        set_transient('wpos_pagespeed_' . $strategy, $result, HOUR_IN_SECONDS);

        return new \WP_REST_Response($result, 200);
    }

    /**
     * Proxy the PageSpeed test through the backend (which holds the API key).
     *
     * @return array|\WP_Error Standardized PageSpeed result or error.
     */
    private function callBackendPageSpeed(string $url, string $strategy)
    {
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }
        $apiUrl = rtrim($apiUrl, '/');

        // Get cached token or request new one
        $token = get_transient('wpos_connection_token_' . get_current_user_id());

        if (!$token) {
            $licenseKey = Security::getLicenseKey();
            if (empty($licenseKey)) {
                return new \WP_Error(
                    'wpos_no_license',
                    'No license key configured.',
                    ['status' => 403]
                );
            }

            $currentUser = wp_get_current_user();
            $tokenResponse = wp_remote_post($apiUrl . '/api/license/token', [
                'timeout' => 15,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                ],
                'body' => wp_json_encode([
                    'licenseKey' => $licenseKey,
                    'siteUrl'    => home_url(),
                    'userId'     => get_current_user_id(),
                    'userEmail'  => $currentUser->user_email,
                    'userName'   => $currentUser->display_name,
                ]),
                'sslverify' => true,
            ]);

            if (is_wp_error($tokenResponse)) {
                return new \WP_Error(
                    'wpos_token_request_failed',
                    'Failed to obtain authentication token: ' . $tokenResponse->get_error_message(),
                    ['status' => 502]
                );
            }

            $tokenBody = json_decode(wp_remote_retrieve_body($tokenResponse), true);
            if (empty($tokenBody['token'])) {
                return new \WP_Error(
                    'wpos_token_error',
                    'Failed to obtain authentication token.',
                    ['status' => 502]
                );
            }

            $token = $tokenBody['token'];
            set_transient('wpos_connection_token_' . get_current_user_id(), $token, 3600);
        }

        // Call the backend pagespeed proxy
        $response = wp_remote_post($apiUrl . '/api/pagespeed/test', [
            'timeout' => 200,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '0.0.0',
            ],
            'body' => wp_json_encode([
                'url'      => $url,
                'strategy' => $strategy,
            ]),
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            return new \WP_Error(
                'pagespeed_request_failed',
                'PageSpeed backend request failed: ' . $response->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        // Handle 401 - token expired, clear cache
        if ($code === 401) {
            delete_transient('wpos_connection_token_' . get_current_user_id());
            return new \WP_Error(
                'wpos_auth_expired',
                'Authentication expired. Please try again.',
                ['status' => 401]
            );
        }

        if ($code < 200 || $code >= 300) {
            return new \WP_Error(
                'pagespeed_api_error',
                $body['message'] ?? $body['error'] ?? 'PageSpeed API error',
                ['status' => $code]
            );
        }

        if (!is_array($body)) {
            return new \WP_Error(
                'pagespeed_invalid_response',
                'Invalid response from backend.',
                ['status' => 502]
            );
        }

        return $body;
    }

    /**
     * DELETE /v2/optimization/pagespeed-cache — Clear cached results.
     */
    public function clearPageSpeedCache(\WP_REST_Request $request): \WP_REST_Response
    {
        delete_transient('wpos_pagespeed_mobile');
        delete_transient('wpos_pagespeed_desktop');

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'PageSpeed cache cleared.',
        ], 200);
    }

    // ========================================================================
    // Internal helpers
    // ========================================================================

    /**
     * Get cached PageSpeed result for a strategy.
     */
    private function getCachedResult(string $strategy): ?array
    {
        $cached = get_transient('wpos_pagespeed_' . $strategy);
        return is_array($cached) ? $cached : null;
    }

    /**
     * Get image optimization stats (mirrors ImageEndpoints::getStats logic).
     */
    private function getImageStats(): array
    {
        global $wpdb;

        $totalImages = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts}
                 WHERE post_type = 'attachment'
                 AND post_mime_type LIKE %s
                 AND post_status = 'inherit'",
                'image/%'
            )
        );

        $optimizedCount = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                 WHERE p.post_type = 'attachment'
                 AND p.post_mime_type LIKE %s
                 AND p.post_status = 'inherit'
                 AND pm.meta_key = %s
                 AND pm.meta_value = %s",
                'image/%',
                '_wpos_optimized',
                '1'
            )
        );

        $originalTotal = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(CAST(pm.meta_value AS UNSIGNED)), 0)
                 FROM {$wpdb->postmeta} pm
                 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                 INNER JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id
                 WHERE p.post_type = 'attachment'
                 AND pm.meta_key = %s
                 AND pm2.meta_key = %s
                 AND pm2.meta_value = %s",
                '_wpos_original_size',
                '_wpos_optimized',
                '1'
            )
        );

        $optimizedTotal = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(CAST(pm.meta_value AS UNSIGNED)), 0)
                 FROM {$wpdb->postmeta} pm
                 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                 INNER JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id
                 WHERE p.post_type = 'attachment'
                 AND pm.meta_key = %s
                 AND pm2.meta_key = %s
                 AND pm2.meta_value = %s",
                '_wpos_optimized_size',
                '_wpos_optimized',
                '1'
            )
        );

        $bytesSaved = max(0, $originalTotal - $optimizedTotal);
        $savingsPercent = $originalTotal > 0 ? round(($bytesSaved / $originalTotal) * 100, 1) : 0;

        return [
            'total'           => $totalImages,
            'optimized'       => $optimizedCount,
            'unoptimized'     => $totalImages - $optimizedCount,
            'bytes_saved'     => $bytesSaved,
            'savings_percent' => $savingsPercent,
        ];
    }

    /**
     * Get database health stats (mirrors OptionsEndpoints::getStats logic).
     */
    private function getDatabaseStats(): array
    {
        global $wpdb;

        $totalOptions = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}");

        $autoloadedCount = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload IN ('yes', 'on', 'auto')"
        );

        $autoloadedSize = (int) $wpdb->get_var(
            "SELECT COALESCE(SUM(LENGTH(option_value)), 0) FROM {$wpdb->options} WHERE autoload IN ('yes', 'on', 'auto')"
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

        return [
            'total_options'           => $totalOptions,
            'autoloaded_count'        => $autoloadedCount,
            'autoloaded_size_bytes'   => $autoloadedSize,
            'transient_count'         => $transientCount,
            'expired_transient_count' => $expiredTransientCount + $expiredSiteTransientCount,
        ];
    }
}
