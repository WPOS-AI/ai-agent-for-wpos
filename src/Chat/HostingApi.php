<?php
/**
 * Hosting provider connections — REST forwarder for the Connectors tab.
 *
 * The workspace's hosting accounts (Kinsta, WP Engine, …) live on the backend,
 * keyed by WORKSPACE, so one connected in the WPOS dashboard shows here and
 * one connected here shows there. This class only forwards:
 *
 *   {api_url}/api/hosting/site/{list|connect|disconnect}
 *
 * with the site's licence key in the POST body (never in a URL). Credentials
 * pass straight through to the backend, which verifies them with the provider
 * and stores them encrypted; nothing is kept or logged on this site, and no
 * response carries a key back.
 *
 * Gated by the member's hosting grants, which are separate from the connector
 * grants because one hosting key reaches every site in the workspace:
 * hosting.view / hosting.connect / hosting.disconnect (Security.php).
 *
 * @package WPOS
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

class HostingApi {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    public static function init(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        // Logged-in users only (no _nopriv_ twin): where the backend's OAuth callback bounces the popup.
        add_action('admin_post_' . \WPOS\Core\LegacyProtocol::HOSTING_OAUTH_ACTION, [self::class, 'oauthCompletePage']);
    }

    public static function registerRoutes(): void {
        // GET /hosting-providers — catalogue + this workspace's connections.
        register_rest_route(self::REST_NAMESPACE, '/hosting-providers', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'listProviders'],
            'permission_callback' => [Security::class, 'restHostingViewPermissionCallback'],
        ]);

        // POST /hosting-connect — Body: { provider, credentials: {…} }
        register_rest_route(self::REST_NAMESPACE, '/hosting-connect', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'connect'],
            'permission_callback' => [Security::class, 'restHostingConnectPermissionCallback'],
        ]);

        // POST /hosting-oauth-start — Body: { provider } → { url } to open in a popup
        register_rest_route(self::REST_NAMESPACE, '/hosting-oauth-start', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'oauthStart'],
            'permission_callback' => [Security::class, 'restHostingConnectPermissionCallback'],
        ]);

        // POST /hosting-oauth-complete — Body: { code, state }. The backend checks the
        // state against this site's licence and the logged-in user who started it.
        register_rest_route(self::REST_NAMESPACE, '/hosting-oauth-complete', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'oauthComplete'],
            'permission_callback' => [Security::class, 'restHostingConnectPermissionCallback'],
        ]);

        // POST /hosting-disconnect — Body: { provider }
        register_rest_route(self::REST_NAMESPACE, '/hosting-disconnect', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'disconnect'],
            'permission_callback' => [Security::class, 'restHostingDisconnectPermissionCallback'],
        ]);
    }

    public static function listProviders(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        return self::forward('/api/hosting/site/list', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);
    }

    public static function connect(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $provider = isset($body['provider']) ? (string) $body['provider'] : '';
        if (!self::isValidProvider($provider)) {
            return new \WP_REST_Response(['error' => 'Invalid provider'], 400);
        }

        /* Only flat string fields, trimmed and capped — the backend re-checks
           every field against the provider's own list. */
        $credentials = [];
        if (isset($body['credentials']) && is_array($body['credentials'])) {
            foreach ($body['credentials'] as $name => $value) {
                if (!is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name)) continue;
                if (!is_string($value)) continue;
                $credentials[$name] = substr(trim($value), 0, 4096);
            }
        }

        return self::forward('/api/hosting/site/connect', [
            'licenseKey'  => $licenseKey,
            'siteId'      => $siteId,
            'provider'    => $provider,
            'credentials' => (object) $credentials,
            'wpUserId'    => get_current_user_id(),
        ]);
    }

    public static function oauthStart(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $provider = isset($body['provider']) ? (string) $body['provider'] : '';
        if (!self::isValidProvider($provider)) {
            return new \WP_REST_Response(['error' => 'Invalid provider'], 400);
        }

        return self::forward('/api/hosting/site/oauth/start', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
            'provider'   => $provider,
            'wpUserId'   => get_current_user_id(),
        ]);
    }

    public static function oauthComplete(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $code = isset($body['code']) && is_string($body['code']) ? substr($body['code'], 0, 4096) : '';
        $state = isset($body['state']) && is_string($body['state']) ? substr($body['state'], 0, 8192) : '';
        if ($code === '' || $state === '') {
            return new \WP_REST_Response(['error' => 'Missing code or state'], 400);
        }

        return self::forward('/api/hosting/site/oauth/complete', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
            'code'       => $code,
            'state'      => $state,
            'wpUserId'   => get_current_user_id(),
        ]);
    }

    /**
     * The popup's landing page, reached from the backend's OAuth callback. It only
     * renders a tiny page: the finishing happens in the REST route above (nonce,
     * hosting.connect grant, licence key), so a forwarded link that lands in a
     * browser that is not logged in to THIS site goes nowhere.
     */
    public static function oauthCompletePage(): void {
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';

        foreach (self::completePageHeaders() as $name => $value) {
            header($name . ': ' . $value);
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone popup page built by completePageHtml(): text via esc_html__(), config via wp_json_encode() with JSON_HEX_* flags.
        echo self::completePageHtml($code, $state);
        exit;
    }

    /**
     * Headers for the completion page: never cached, and no Referer (the code is in the URL).
     *
     * @return array<string,string>
     * @internal Public for tests.
     */
    public static function completePageHeaders(): array {
        return array_merge(
            wp_get_nocache_headers(),
            ['Referrer-Policy' => 'no-referrer', 'Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /**
     * The page itself. code/state go into the inline script as JSON with every HTML-significant
     * character hex-escaped, so a hostile value cannot close the script tag.
     *
     * @internal Public for tests.
     */
    public static function completePageHtml(string $code, string $state): string {
        $config = wp_json_encode([
            'url'    => esc_url_raw(rest_url(self::REST_NAMESPACE . '/hosting-oauth-complete')),
            'nonce'  => wp_create_nonce('wp_rest'),
            'code'   => $code,
            'state'  => $state,
            'done'   => __('Connected. You can close this window.', 'ai-agent-for-wpos'),
            'failed' => __('Could not finish connecting. Please try again.', 'ai-agent-for-wpos'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<!doctype html><meta charset="utf-8"><title>' . esc_html__('Connecting…', 'ai-agent-for-wpos') . '</title>'
            . '<body style="font-family:system-ui,sans-serif;text-align:center;padding:48px"><p id="m">' . esc_html__('Connecting…', 'ai-agent-for-wpos') . '</p>'
            . '<script>(function(){var c=' . $config . ';var m=document.getElementById("m");'
            . 'function end(ok,t){m.textContent=t;try{if(window.opener)window.opener.postMessage({type:' . wp_json_encode(\WPOS\Core\LegacyProtocol::HOSTING_OAUTH_MESSAGE) . ',ok:ok,message:t},window.location.origin)}catch(e){}if(ok)setTimeout(function(){window.close()},800)}'
            . 'fetch(c.url,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":c.nonce},body:JSON.stringify({code:c.code,state:c.state})})'
            . '.then(function(r){return r.json().catch(function(){return{}}).then(function(d){end(r.ok,r.ok?c.done:(d&&d.error)||c.failed)})})'
            . '.catch(function(){end(false,c.failed)});})();</script></body>';
    }

    public static function disconnect(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) return $verified;

        [$licenseKey, $siteId, $err] = self::resolveCredentials();
        if ($err !== null) return $err;

        $body = $request->get_json_params();
        $provider = isset($body['provider']) ? (string) $body['provider'] : '';
        if (!self::isValidProvider($provider)) {
            return new \WP_REST_Response(['error' => 'Invalid provider'], 400);
        }

        return self::forward('/api/hosting/site/disconnect', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
            'provider'   => $provider,
        ]);
    }

    // ----------------------------------------------------------------------

    /** Provider ids are one lowercase word (kinsta, wpengine, rocketnet, …). */
    private static function isValidProvider(string $provider): bool {
        return (bool) preg_match('/^[a-z0-9]{2,32}$/', $provider);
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

    private static function forward(string $endpoint, array $payload) {
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }

        $response = wp_remote_post(rtrim($apiUrl, '/') . $endpoint, [
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'       => 'application/json',
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
            'body'      => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            return new \WP_REST_Response(['error' => $response->get_error_message()], 502);
        }
        $code = wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        return new \WP_REST_Response(
            is_array($decoded) ? $decoded : ['error' => 'Unexpected response from WPOS'],
            $code ?: 500
        );
    }
}
