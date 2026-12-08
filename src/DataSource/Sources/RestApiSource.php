<?php
/**
 * REST API Data Source
 *
 * @package WPOS
 */

namespace WPOS\DataSource\Sources;

defined('ABSPATH') || exit;

use WPOS\DataSource\DataSourceInterface;

/**
 * Data source for external REST APIs
 */
class RestApiSource implements DataSourceInterface {

    /**
     * Default cache TTL in seconds
     */
    const DEFAULT_CACHE_TTL = 300;

    /**
     * Maximum number of retry attempts
     */
    const MAX_RETRIES = 3;

    /**
     * Base delay between retries in milliseconds
     */
    const RETRY_DELAY_MS = 1000;

    /**
     * Maximum redirect hops followed manually (matches the WP HTTP API
     * default of 5 that requestPinned() replaces).
     */
    const MAX_REDIRECTS = 5;

    /**
     * WP_Error codes from requestPinned() that will never succeed on retry.
     */
    private const NON_RETRYABLE_ERRORS = ['wpos_ssrf_blocked', 'wpos_too_many_redirects'];

    /**
     * {@inheritdoc}
     */
    public function getType(): string {
        return 'rest_api';
    }

    /**
     * {@inheritdoc}
     */
    public function getLabel(): string {
        return __('REST API', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function getDescription(): string {
        return __('Fetch data from external REST APIs with caching support.', 'ai-agent-for-wpos');
    }

    /**
     * {@inheritdoc}
     */
    public function fetch(array $settings, array $config): array {
        $endpoint = $config['endpoint'] ?? '';

        if (empty($endpoint)) {
            return [];
        }

        // Validate URL to prevent SSRF attacks
        if (!$this->isValidEndpoint($endpoint)) {
            \error_log('WPOS REST API Error: Invalid or blocked endpoint URL');
            return [];
        }

        $method = strtoupper($config['method'] ?? 'GET');
        $headers = $this->parseHeaders($config['headers'] ?? '');
        $cache_ttl = (int) ($config['cache_ttl'] ?? self::DEFAULT_CACHE_TTL);

        // Build URL with query parameters if GET
        if ($method === 'GET' && !empty($config['query_params'])) {
            $query = $this->parseQueryParams($config['query_params']);
            if (!empty($query)) {
                $endpoint .= (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query($query);
            }
        }

        // Generate cache key. It must cover everything that can change the
        // response: the request body and the credentials, not just the URL and
        // the author-typed headers. Otherwise a response fetched WITH one
        // widget's credentials is replayed to any other widget (or visitor)
        // hitting the same URL without them, and vice versa (XB-CACHE).
        $cache_key = $this->buildCacheKey($endpoint, $method, $headers, $config);

        // Check cache
        if ($cache_ttl > 0) {
            $cached = get_transient($cache_key);
            if ($cached !== false) {
                return $cached;
            }
        }

        // Make request
        $response = $this->makeRequest($endpoint, $method, $headers, $config);

        if ($response === null) {
            return [];
        }

        // Check if response contains error
        if (isset($response['error']) && $response['error'] === true) {
            // Return empty array but log the error details
            \error_log('WPOS REST API: Datasource failed - ' . ($response['message'] ?? 'Unknown error'));
            return [];
        }

        // Parse JSON path if specified
        $json_path = $config['json_path'] ?? '';
        if (!empty($json_path)) {
            $response = $this->extractJsonPath($response, $json_path);
        }

        // Ensure we have an array
        if (!is_array($response)) {
            $response = [$response];
        }

        // Ensure items are arrays (not objects)
        $items = array_map(function($item) {
            if (is_object($item)) {
                return (array) $item;
            }
            if (!is_array($item)) {
                return ['value' => $item];
            }
            return $item;
        }, $response);

        // Apply field mapping if configured
        if (!empty($config['field_mapping'])) {
            $items = $this->applyFieldMapping($items, $config['field_mapping']);
        }

        // Cache response
        if ($cache_ttl > 0 && !empty($items)) {
            set_transient($cache_key, $items, $cache_ttl);
        }

        return $items;
    }

    /**
     * Make HTTP request with retry logic
     *
     * @param string $endpoint URL
     * @param string $method HTTP method
     * @param array $headers Headers
     * @param array $config Full config
     * @return array|null
     */
    private function makeRequest(string $endpoint, string $method, array $headers, array $config): ?array {
        $args = [
            'method' => $method,
            'timeout' => (int) ($config['timeout'] ?? 15),
            'headers' => $headers,
        ];

        // Add body for POST/PUT/PATCH
        if (in_array($method, ['POST', 'PUT', 'PATCH']) && !empty($config['body'])) {
            $body = $config['body'];

            // If JSON, encode it
            if (isset($headers['Content-Type']) && strpos($headers['Content-Type'], 'application/json') !== false) {
                if (is_array($body)) {
                    $args['body'] = wp_json_encode($body);
                } else {
                    $args['body'] = $body;
                }
            } else {
                $args['body'] = $body;
            }
        }

        // Add authentication
        if (!empty($config['auth_type'])) {
            $this->addAuthentication($args, $config);
        }

        // Retry logic
        $last_error = null;
        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                // DNS-rebinding-safe request: resolve once, validate, PIN the
                // vetted IP for the actual connect, and re-validate + re-pin
                // every redirect hop (security audit M2).
                $response = $this->requestPinned($endpoint, $args);

                if (is_wp_error($response)) {
                    // A destination the SSRF guard refused (on the first hop or
                    // on a redirect) or a redirect loop is deterministic:
                    // retrying only re-dials the public hops and sleeps, i.e.
                    // amplifies a hostile endpoint into self-inflicted load.
                    // Only transient transport failures fall through to retry.
                    if (in_array($response->get_error_code(), self::NON_RETRYABLE_ERRORS, true)) {
                        \error_log("WPOS REST API Error: {$response->get_error_message()} from {$endpoint} (not retried)");
                        return [
                            'error' => true,
                            'message' => $response->get_error_message(),
                            'endpoint' => $endpoint,
                            'attempts' => $attempt,
                        ];
                    }
                    throw new \Exception($response->get_error_message());
                }

                $status_code = wp_remote_retrieve_response_code($response);

                // Success
                if ($status_code >= 200 && $status_code < 300) {
                    $body = wp_remote_retrieve_body($response);
                    $data = json_decode($body, true);

                    if (json_last_error() !== JSON_ERROR_NONE) {
                        throw new \Exception('Invalid JSON response: ' . json_last_error_msg());
                    }

                    // Log successful retry if not first attempt
                    if ($attempt > 1) {
                        \WPOS\Support\Log::debug("WPOS REST API: Succeeded on attempt {$attempt}/{self::MAX_RETRIES} for {$endpoint}");
                    }

                    return $data;
                }

                // Server errors (5xx) are retryable
                if ($status_code >= 500 && $attempt < self::MAX_RETRIES) {
                    $error_msg = "HTTP {$status_code} (attempt {$attempt}/{self::MAX_RETRIES})";
                    \WPOS\Support\Log::debug("WPOS REST API: {$error_msg} from {$endpoint}, retrying...");

                    // Exponential backoff: 1s, 2s, 3s
                    usleep(self::RETRY_DELAY_MS * $attempt * 1000);
                    continue;
                }

                // Client errors (4xx) or final attempt - don't retry
                throw new \Exception("HTTP {$status_code}");

            } catch (\Exception $e) {
                $last_error = $e->getMessage();

                // If this is the last attempt, log and return error structure
                if ($attempt === self::MAX_RETRIES) {
                    \error_log("WPOS REST API Error: {$last_error} from {$endpoint} (failed after {$attempt} attempts)");
                    return [
                        'error' => true,
                        'message' => $last_error,
                        'endpoint' => $endpoint,
                        'attempts' => $attempt,
                    ];
                }

                // Log retry
                \WPOS\Support\Log::debug("WPOS REST API: {$last_error} from {$endpoint} (attempt {$attempt}/{self::MAX_RETRIES}), retrying...");

                // Wait before retry
                usleep(self::RETRY_DELAY_MS * $attempt * 1000);
            }
        }

        // Should never reach here, but just in case
        return null;
    }

    /**
     * Cache key for a fetch: endpoint, method, headers, body and a keyed hash
     * of the credentials. The credentials are never stored in the clear (the
     * key ends up in wp_options as a transient name).
     *
     * @param string $endpoint Final URL (query string included)
     * @param string $method   HTTP method
     * @param array  $headers  Author-configured headers
     * @param array  $config   Full config
     * @return string
     */
    private function buildCacheKey(string $endpoint, string $method, array $headers, array $config): string {
        $auth = [
            'type' => (string) ($config['auth_type'] ?? ''),
            'username' => (string) ($config['auth_username'] ?? ''),
            'password' => (string) ($config['auth_password'] ?? ''),
            'token' => (string) ($config['auth_token'] ?? ''),
            'key_name' => (string) ($config['api_key_name'] ?? ''),
            'key' => (string) ($config['api_key'] ?? ''),
        ];
        $authFingerprint = hash_hmac('sha256', (string) wp_json_encode($auth), wp_salt('auth'));

        return 'ewb_api_' . md5(
            $endpoint . '|' . $method . '|' . serialize($headers) . '|' . serialize($config['body'] ?? '') . '|' . $authFingerprint
        );
    }

    /**
     * Add authentication to request
     *
     * @param array $args Request arguments
     * @param array $config Config
     */
    private function addAuthentication(array &$args, array $config): void {
        switch ($config['auth_type']) {
            case 'basic':
                $credentials = base64_encode($config['auth_username'] . ':' . $config['auth_password']);
                $args['headers']['Authorization'] = 'Basic ' . $credentials;
                break;

            case 'bearer':
                $args['headers']['Authorization'] = 'Bearer ' . $config['auth_token'];
                break;

            case 'api_key':
                $key_name = $config['api_key_name'] ?? 'X-API-Key';
                $args['headers'][$key_name] = $config['api_key'];
                break;
        }
    }

    /**
     * Parse headers string to array
     *
     * @param string|array $headers Headers
     * @return array
     */
    private function parseHeaders($headers): array {
        if (is_array($headers)) {
            return $headers;
        }

        if (empty($headers)) {
            return [];
        }

        $parsed = [];
        $lines = explode("\n", $headers);

        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;

            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $parsed[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $parsed;
    }

    /**
     * Parse query parameters
     *
     * @param string|array $params Parameters
     * @return array
     */
    private function parseQueryParams($params): array {
        if (is_array($params)) {
            return $params;
        }

        if (empty($params)) {
            return [];
        }

        parse_str($params, $parsed);
        return $parsed;
    }

    /**
     * Extract data using JSON path
     *
     * @param array $data Data
     * @param string $path Path (e.g., "data.items" or "results[0].data")
     * @return mixed
     */
    private function extractJsonPath(array $data, string $path) {
        $keys = preg_split('/\.|\[|\]/', $path, -1, PREG_SPLIT_NO_EMPTY);

        $current = $data;

        foreach ($keys as $key) {
            if (is_array($current) && isset($current[$key])) {
                $current = $current[$key];
            } elseif (is_object($current) && isset($current->$key)) {
                $current = $current->$key;
            } else {
                return [];
            }
        }

        return $current;
    }

    /**
     * Apply field mapping to items
     *
     * @param array $items Items
     * @param array $mapping Field mapping
     * @return array
     */
    private function applyFieldMapping(array $items, array $mapping): array {
        return array_map(function($item) use ($mapping) {
            $mapped = [];

            foreach ($mapping as $target_key => $source_key) {
                if (isset($item[$source_key])) {
                    $mapped[$target_key] = $item[$source_key];
                }
            }

            // Include unmapped fields
            return array_merge($item, $mapped);
        }, $items);
    }

    /**
     * {@inheritdoc}
     */
    public function getAvailableFields(): array {
        return [
            // Dynamic - depends on API response
            '*' => ['type' => 'dynamic', 'label' => 'API Response Fields'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getConfigSchema(): array {
        return [
            'endpoint' => [
                'type' => 'text',
                'label' => 'API Endpoint',
                'placeholder' => 'https://api.example.com/data',
            ],
            'method' => [
                'type' => 'select',
                'label' => 'HTTP Method',
                'options' => [
                    'GET' => 'GET',
                    'POST' => 'POST',
                    'PUT' => 'PUT',
                    'PATCH' => 'PATCH',
                    'DELETE' => 'DELETE',
                ],
                'default' => 'GET',
            ],
            'headers' => [
                'type' => 'textarea',
                'label' => 'Headers',
                'placeholder' => "Content-Type: application/json\nAccept: application/json",
            ],
            'json_path' => [
                'type' => 'text',
                'label' => 'JSON Path',
                'placeholder' => 'data.items',
                'description' => 'Path to extract from response',
            ],
            'cache_ttl' => [
                'type' => 'number',
                'label' => 'Cache Duration (seconds)',
                'default' => 300,
                'min' => 0,
            ],
            'auth_type' => [
                'type' => 'select',
                'label' => 'Authentication',
                'options' => [
                    '' => 'None',
                    'basic' => 'Basic Auth',
                    'bearer' => 'Bearer Token',
                    'api_key' => 'API Key',
                ],
                'default' => '',
            ],
        ];
    }

    /**
     * Validate endpoint URL to prevent SSRF attacks
     *
     * The verdict is the same one requestPinned() enforces on every hop, so
     * this is safe to call from anywhere (it resolves DNS, once).
     *
     * @param string $url URL to validate
     * @return bool
     */
    public function isValidEndpoint(string $url): bool {
        return $this->resolvePinnedEndpoint($url) !== null;
    }

    /**
     * Is this IP address one an outbound widget request must never reach?
     *
     * Deliberately NOT filter_var(FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE):
     * that flag set differs between PHP versions and misses CGNAT 100.64/10,
     * IPv4-mapped/compatible IPv6, NAT64, 6to4 and Teredo forms that all
     * carry an internal IPv4 target. Anything that is not a parseable IP is
     * reported as blocked (fail closed).
     *
     * @param string $ip IPv4 or IPv6 literal (brackets tolerated)
     * @return bool True when the address is private / reserved / internal
     */
    public static function isReservedIp(string $ip): bool {
        $ip = trim($ip);
        if (strlen($ip) > 2 && $ip[0] === '[' && substr($ip, -1) === ']') {
            $ip = substr($ip, 1, -1);
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return true;
        }

        if (strlen($bin) === 4) {
            return self::isReservedV4($bin);
        }

        // IPv6. Anything that embeds an IPv4 target is judged on that target.
        if (self::inPrefix($bin, '::', 96)) {
            // ::/128 (unspecified), ::1 (loopback) and the deprecated
            // IPv4-compatible ::a.b.c.d form: all internal, all blocked.
            return true;
        }
        if (self::inPrefix($bin, '::ffff:0:0', 96)) {
            return self::isReservedV4(substr($bin, 12, 4)); // IPv4-mapped
        }
        if (self::inPrefix($bin, '64:ff9b::', 96)) {
            return self::isReservedV4(substr($bin, 12, 4)); // NAT64
        }
        if (self::inPrefix($bin, '2002::', 16)) {
            return self::isReservedV4(substr($bin, 2, 4)); // 6to4
        }

        static $blocked6 = [
            ['64:ff9b:1::', 48],  // NAT64 local use
            ['100::', 64],        // discard-only
            ['2001::', 23],       // IETF protocol assignments (Teredo, ORCHID, ...)
            ['2001:db8::', 32],   // documentation
            ['3fff::', 20],       // documentation
            ['fc00::', 7],        // unique local
            ['fe80::', 10],       // link-local
            ['fec0::', 10],       // deprecated site-local
            ['ff00::', 8],        // multicast
        ];
        foreach ($blocked6 as [$prefix, $bits]) {
            if (self::inPrefix($bin, $prefix, $bits)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $bin 4-byte packed IPv4 address
     */
    private static function isReservedV4(string $bin): bool {
        static $blocked4 = [
            ['0.0.0.0', 8],        // "this" network
            ['10.0.0.0', 8],       // RFC1918
            ['100.64.0.0', 10],    // CGNAT
            ['127.0.0.0', 8],      // loopback (the whole /8, not just .1)
            ['169.254.0.0', 16],   // link-local, incl. cloud metadata 169.254.169.254
            ['172.16.0.0', 12],    // RFC1918
            ['192.0.0.0', 24],     // IETF protocol assignments
            ['192.0.2.0', 24],     // documentation
            ['192.88.99.0', 24],   // 6to4 relay anycast
            ['192.168.0.0', 16],   // RFC1918
            ['198.18.0.0', 15],    // benchmarking
            ['198.51.100.0', 24],  // documentation
            ['203.0.113.0', 24],   // documentation
            ['224.0.0.0', 4],      // multicast
            ['240.0.0.0', 4],      // reserved + broadcast
        ];
        foreach ($blocked4 as [$prefix, $bits]) {
            if (self::inPrefix($bin, $prefix, $bits)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does the packed address $bin fall inside $prefix/$bits?
     *
     * @param string $bin    Packed address (inet_pton output)
     * @param string $prefix Textual prefix address, same family as $bin
     * @param int    $bits   Prefix length
     */
    private static function inPrefix(string $bin, string $prefix, int $bits): bool {
        $net = @inet_pton($prefix);
        if ($net === false || strlen($net) !== strlen($bin)) {
            return false;
        }
        $whole = intdiv($bits, 8);
        if ($whole > 0 && substr($bin, 0, $whole) !== substr($net, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($bin[$whole]) & $mask) === (ord($net[$whole]) & $mask);
    }

    /**
     * Every address (A and AAAA) a hostname resolves to.
     *
     * Protected so tests can substitute a fake resolver instead of putting a
     * real DNS query on the wire.
     *
     * @param string $host Hostname (never an IP literal)
     * @return string[]
     */
    protected function resolveHostAddresses(string $host): array {
        $addresses = [];

        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $addresses = array_merge($addresses, $v4);
        }

        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (!empty($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Validate an endpoint and resolve it ONCE, returning the host/port/IP
     * triple to pin for the actual connect. Null when blocked/unresolvable.
     *
     * Checks, in order:
     *  - http/https only; no userinfo, backslash, control/space, percent-escape
     *    or non-ASCII in the authority (parser-differential tricks such as
     *    http://good@evil/, http://evil\@good/, IDN/fullwidth digits)
     *  - literal hosts (IPv4, bracketed IPv6) are judged directly; numeric
     *    encodings curl would still accept (decimal 2130706433, octal 0177.1,
     *    hex 0x7f.1, short 127.1) are refused outright
     *  - hostnames: no localhost/.local/.internal-style names, and EVERY
     *    resolved address (A and AAAA) must be public — one bad record blocks
     *
     * This closes the DNS-rebinding TOCTOU (security audit M2): the IP
     * validated here is the IP curl connects to (CURLOPT_RESOLVE via the
     * http_api_curl hook in requestPinned()).
     *
     * @param string $url URL to resolve and validate
     * @return array|null ['host' => string, 'port' => int, 'ip' => string, 'literal' => bool] or null
     */
    private function resolvePinnedEndpoint(string $url): ?array {
        // The authority is what curl connects to. Vet it on the raw string so a
        // parser difference between wp_parse_url() and curl cannot hide a host.
        if (!preg_match('#^[a-z][a-z0-9+.\-]*://([^/?\#]*)#i', $url, $m)) {
            return null;
        }
        $authority = $m[1];
        if ($authority === '' || preg_match('/[@\\\\%\s\x00-\x1f\x7f-\xff]/', $authority)) {
            return null;
        }

        $parsed = wp_parse_url($url);
        if ($parsed === false || empty($parsed['host'])) {
            return null;
        }
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return null;
        }

        // Only allow HTTP and HTTPS
        $scheme = strtolower($parsed['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower($parsed['host']);
        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));

        // Bracketed IPv6 literal: wp_parse_url() keeps the brackets.
        $bare = $host;
        if ($host[0] === '[') {
            if (substr($host, -1) !== ']') {
                return null;
            }
            $bare = substr($host, 1, -1);
            if (filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
            return self::isReservedIp($bare) ? null : $this->applyValidateFilter(
                ['host' => $host, 'port' => $port, 'ip' => $bare, 'literal' => true],
                $url
            );
        }

        // Canonical dotted-quad IPv4 literal.
        if (filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isReservedIp($bare) ? null : $this->applyValidateFilter(
                ['host' => $host, 'port' => $port, 'ip' => $bare, 'literal' => true],
                $url
            );
        }

        // Anything else must be a plain ASCII hostname without a trailing dot
        // ("localhost." must not sneak past the name blocklist).
        if (!preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host)) {
            return null;
        }
        // All-numeric / 0x-hex labels are alternate IPv4 spellings that
        // inet_aton() (and so curl) accept: 2130706433, 0177.0.0.1, 0x7f.1,
        // 127.1. No real hostname looks like that; refuse rather than decode.
        if (preg_match('/^(?:0x[0-9a-f]*|[0-9]+)(?:\.(?:0x[0-9a-f]*|[0-9]+))*$/', $host)) {
            return null;
        }

        // Internal-looking names.
        if ($host === 'localhost' || $host === 'localdomain') {
            return null;
        }
        if (preg_match('/\.(?:localhost|local|localdomain|internal|intranet|lan|home\.arpa)$/', $host)) {
            return null;
        }

        // Resolve once, validate EVERY address (A and AAAA), pin the first.
        $addresses = $this->resolveHostAddresses($host);
        if ($addresses === []) {
            // Unresolvable: fail closed — the request could not succeed anyway,
            // and proceeding unpinned would reopen the rebinding window.
            return null;
        }
        foreach ($addresses as $address) {
            if (self::isReservedIp($address)) {
                return null;
            }
        }

        return $this->applyValidateFilter(
            ['host' => $host, 'port' => $port, 'ip' => $addresses[0], 'literal' => false],
            $url
        );
    }

    /**
     * Run the site-level veto filter over an already-vetted endpoint.
     *
     * @param array  $pin Pin triple
     * @param string $url The URL being validated
     * @return array|null $pin, or null when the filter vetoes it
     */
    private function applyValidateFilter(array $pin, string $url): ?array {
        /**
         * Filter to allow additional URL validation
         *
         * @param bool $is_valid Whether the URL is valid
         * @param string $url The URL being validated
         */
        return apply_filters('wpos/rest_api/validate_url', true, $url) ? $pin : null;
    }

    /**
     * wp_remote_request() with the resolved IP pinned at connect time and
     * redirects followed manually so every hop is re-validated and re-pinned.
     *
     * The pin uses CURLOPT_RESOLVE through the `http_api_curl` action, so it
     * applies whenever WordPress uses the (default) curl transport. On the
     * rare stream-socket fallback, or behind WP_PROXY_HOST, the pin is a
     * no-op (residual DNS-rebinding window); per-hop re-validation and the
     * resolve-once check still apply.
     *
     * @param string $url  Validated endpoint URL
     * @param array  $args wp_remote_request() args (method/timeout/headers/body)
     * @return array|\WP_Error Final HTTP response, or WP_Error when a hop is blocked
     */
    private function requestPinned(string $url, array $args) {
        $current = $url;
        // Follow redirects ourselves: WP core sets follow_redirects=false when
        // redirection is 0, returning the raw 3xx for us to re-validate.
        $args['redirection'] = 0;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $pin = $this->resolvePinnedEndpoint($current);
            if ($pin === null) {
                return new \WP_Error(
                    'wpos_ssrf_blocked',
                    sprintf('Endpoint blocked for security (private/unresolvable target)%s', $hop > 0 ? ' on redirect' : '')
                );
            }

            $pin_hook = null;
            if (empty($pin['literal'])) {
                $pin_hook = function ($handle) use ($pin) {
                    if (defined('CURLOPT_RESOLVE')) {
                        $ip = strpos($pin['ip'], ':') !== false ? '[' . $pin['ip'] . ']' : $pin['ip'];
                        // "+" forces curl to replace any cached entry for this host.
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Runs inside the http_api_curl hook of wp_remote_*() to pin the vetted IP (SSRF guard); the request itself goes through the WP HTTP API.
                        curl_setopt($handle, CURLOPT_RESOLVE, [
                            sprintf('+%s:%d:%s', $pin['host'], $pin['port'], $ip),
                        ]);
                    }
                };
                add_action('http_api_curl', $pin_hook);
            }
            try {
                $response = wp_remote_request($current, $args);
            } finally {
                if ($pin_hook !== null) {
                    remove_action('http_api_curl', $pin_hook);
                }
            }

            if (is_wp_error($response)) {
                return $response;
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                return $response;
            }

            $location = wp_remote_retrieve_header($response, 'location');
            if (is_array($location)) {
                $location = reset($location);
            }
            if (empty($location) || !is_string($location)) {
                return $response;
            }
            // Resolve relative redirects against the current URL.
            if (class_exists('\WP_Http') && method_exists('\WP_Http', 'make_absolute_url')) {
                $location = \WP_Http::make_absolute_url($location, $current);
            }
            // 303 (and 301/302 on POST) downgrade to GET per the HTTP spec.
            $method = strtoupper($args['method'] ?? 'GET');
            if ($status === 303 || (in_array($status, [301, 302], true) && $method === 'POST')) {
                $args['method'] = 'GET';
                unset($args['body']);
            }
            // Never carry credentials to a different origin: drop every header
            // except a small harmless allowlist (Authorization, Cookie, API-key
            // and any author-supplied token header would otherwise leak).
            if (!$this->sameOrigin($current, $location)) {
                $args['headers'] = array_filter(
                    (array) ($args['headers'] ?? []),
                    static fn ($name) => in_array(strtolower((string) $name), ['accept', 'accept-language', 'content-type', 'user-agent'], true),
                    ARRAY_FILTER_USE_KEY
                );
            }
            $current = $location;
        }

        return new \WP_Error('wpos_too_many_redirects', sprintf('Too many redirects (limit %d)', self::MAX_REDIRECTS));
    }

    /**
     * Same scheme, host and port?
     */
    private function sameOrigin(string $a, string $b): bool {
        $pa = wp_parse_url($a);
        $pb = wp_parse_url($b);
        if (!is_array($pa) || !is_array($pb)) {
            return false;
        }
        $origin = static function (array $p): string {
            $scheme = strtolower($p['scheme'] ?? '');
            $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
            return $scheme . '://' . strtolower($p['host'] ?? '') . ':' . $port;
        };
        return $origin($pa) === $origin($pb);
    }

    /**
     * {@inheritdoc}
     */
    public function supportsPagination(): bool {
        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function getPaginationData(array $config): array {
        return [
            'current_page' => 1,
            'total_pages' => 1,
            'total_items' => 0,
            'has_next' => false,
            'has_prev' => false,
        ];
    }
}
