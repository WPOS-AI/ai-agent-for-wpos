<?php
/**
 * Email + code sign-in for the onboarding screen.
 *
 *   POST /wpcursor/v1/email-login/send    { email }        → mail a 6-digit code
 *   POST /wpcursor/v1/email-login/verify  { email, code }  → sign in / create the
 *                                                            account and connect
 *
 * A thin proxy to the WPOS backend's /api/email-login/send-code and
 * /verify-code. The backend creates the account if the address has none,
 * registers this site with it (the same registration a pasted licence key gets)
 * and answers with the account's licence key and the /api/license/validate
 * body. On success this stores them through Api::applyConnection(), the same
 * code the licence-key path runs, so the two ways in leave identical state.
 *
 * Nothing is sent to WPOS until an administrator types an email and clicks
 * Send. Administrators only (manage_options), nonce-checked.
 *
 * Contract: spec/wporg-free/EMAIL-CODE-ONBOARDING.md.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

class EmailLoginApi {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /** Backend paths, relative to the API URL. */
    const BACKEND_SEND = '/api/email-login/send-code';
    const BACKEND_VERIFY = '/api/email-login/verify-code';

    public static function init(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void {
        register_rest_route(self::REST_NAMESPACE, '/email-login/send', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'send'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args'                => [
                'email' => [
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_email',
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/email-login/verify', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'verify'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args'                => [
                'email' => [
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_email',
                ],
                'code' => [
                    'required'          => true,
                    'type'              => 'string',
                    // Digits only: "123 456" pasted from the email still works.
                    'sanitize_callback' => static function ($value) {
                        return preg_replace('/\D+/', '', (string) $value);
                    },
                ],
            ],
        ]);
    }

    /**
     * POST /email-login/send
     */
    public static function send(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $email = (string) $request->get_param('email');
        if ($email === '' || !is_email($email)) {
            return self::refusal(400, 'invalid_email', __('Enter a valid email address.', 'ai-agent-for-wpos'));
        }

        /* Same guard as the licence screen: a site that is connected, and that
           its account still lists, is not signed in again from here. Switching
           accounts goes through Clear license. A site whose stored licence is
           dead (removed from the dashboard) or that cannot be checked goes on;
           the backend still refuses a site owned by another workspace. */
        if (Security::hasValidLicense()) {
            $stored = Security::getSiteLicenseKey();
            if ($stored !== '' && Api::siteIsLiveOnAccount($stored) === true) {
                return self::refusal(409, 'already_connected', __('This site is already connected to WPOS. To switch accounts, clear the license in Settings first.', 'ai-agent-for-wpos'));
            }
        }

        $result = self::post(self::BACKEND_SEND, [
            'email'   => $email,
            'siteUrl' => home_url(),
            'source'  => 'plugin',
        ], 20);

        if (is_wp_error($result)) {
            return self::unreachable($result);
        }
        [$status, $body] = $result;

        if ($status >= 200 && $status < 300 && !empty($body['sent'])) {
            Security::logEvent('email_login_code_sent', []);
            return new \WP_REST_Response([
                'sent'               => true,
                'email'              => (string) ($body['email'] ?? $email),
                'expiresInMinutes'   => (int) ($body['expiresInMinutes'] ?? 10),
                'resendAfterSeconds' => (int) ($body['resendAfterSeconds'] ?? 60),
            ], 200);
        }

        return self::backendRefusal($status, $body);
    }

    /**
     * POST /email-login/verify
     */
    public static function verify(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $email = (string) $request->get_param('email');
        $code  = (string) $request->get_param('code');
        if ($email === '' || !is_email($email)) {
            return self::refusal(400, 'invalid_email', __('Enter a valid email address.', 'ai-agent-for-wpos'));
        }
        if (strlen($code) !== 6) {
            return self::refusal(400, 'invalid_code', __('Enter the 6-digit code from the email.', 'ai-agent-for-wpos'));
        }

        // The same site description POST /api/license/validate sends.
        $result = self::post(self::BACKEND_VERIFY, [
            'email'         => $email,
            'code'          => $code,
            'siteUrl'       => home_url(),
            'siteTitle'     => get_bloginfo('name'),
            'wpVersion'     => get_bloginfo('version'),
            'pluginVersion' => WPOS_VERSION,
            'edition'       => \WPOS\Core\Edition::current(),
            'features'      => \WPOS\Core\Edition::features(),
            'wpUserId'      => get_current_user_id(),
            'installId'     => Security::getInstallId(),
        ], 45);

        if (is_wp_error($result)) {
            return self::unreachable($result);
        }
        [$status, $body] = $result;

        if ($status < 200 || $status >= 300 || empty($body['verified'])) {
            return self::backendRefusal($status, $body);
        }

        $licenseKey = Security::normalizePastedKey((string) ($body['licenseKey'] ?? ''));
        $connection = is_array($body['connection'] ?? null) ? $body['connection'] : [];
        $created    = !empty($body['created']);

        if (empty($connection['valid'])) {
            /* Signed in (the account exists, the code is spent), but this site
               could not be added: the free plan already has its site, the site
               belongs to another workspace, the account is locked… The
               backend's sentence says which. */
            Security::logEvent('email_login_connect_refused', [
                'created' => $created,
                'reason'  => isset($connection['reason']) ? sanitize_key((string) $connection['reason']) : '',
            ]);
            return new \WP_REST_Response([
                'valid'     => false,
                'connected' => false,
                'created'   => $created,
                'message'   => isset($connection['message']) && is_string($connection['message'])
                    ? $connection['message']
                    : __('Signed in, but this site could not be connected. Try again in a moment.', 'ai-agent-for-wpos'),
            ] + Api::refusalDetails(false, $connection), 409);
        }

        if ($licenseKey === '' || !Api::applyConnection($licenseKey, $connection)) {
            if ($licenseKey === '') {
                return self::refusal(502, 'missing_license', __('WPOS signed you in but did not return a license. Try again in a moment.', 'ai-agent-for-wpos'));
            }
            return Security::encryptionUnavailableError();
        }

        Security::logEvent('email_login_connected', [
            'created' => $created,
            'siteId'  => $connection['siteId'] ?? null,
        ]);

        return new \WP_REST_Response([
            'valid'     => true,
            'connected' => true,
            'created'   => $created,
            'plan'      => $connection['plan'] ?? null,
            'credits'   => $connection['credits'] ?? null,
        ], 200);
    }

    /**
     * POST JSON to the backend, keeping the status and body of a refusal (the
     * screen needs `code`, `retryAfter` and `attemptsLeft`, not just a sentence).
     *
     * @return array{0:int,1:array}|\WP_Error
     */
    private static function post(string $path, array $data, int $timeout) {
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }
        $url = rtrim($apiUrl, '/') . $path;

        $response = wp_remote_post($url, [
            'timeout'   => $timeout,
            'headers'   => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => WPOS_VERSION,
            ],
            'body'      => wp_json_encode($data),
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        return [(int) wp_remote_retrieve_response_code($response), is_array($decoded) ? $decoded : []];
    }

    /** A backend refusal, passed on with its status and the fields the screen reads. */
    private static function backendRefusal(int $status, array $body): \WP_REST_Response {
        $code    = isset($body['code']) && is_string($body['code']) ? sanitize_key($body['code']) : 'request_failed';
        $message = isset($body['error']) && is_string($body['error']) ? $body['error']
            : (isset($body['message']) && is_string($body['message']) ? $body['message']
            : __('WPOS could not complete the request. Try again in a moment.', 'ai-agent-for-wpos'));

        $out = ['valid' => false, 'sent' => false, 'code' => $code, 'message' => $message];
        if (isset($body['retryAfter']) && is_numeric($body['retryAfter'])) {
            $out['retryAfter'] = (int) $body['retryAfter'];
        }
        if (isset($body['attemptsLeft']) && is_numeric($body['attemptsLeft'])) {
            $out['attemptsLeft'] = (int) $body['attemptsLeft'];
        }
        $status = ($status >= 400 && $status < 600) ? $status : 502;
        return new \WP_REST_Response($out, $status);
    }

    private static function refusal(int $status, string $code, string $message): \WP_REST_Response {
        return new \WP_REST_Response(['valid' => false, 'sent' => false, 'code' => $code, 'message' => $message], $status);
    }

    private static function unreachable(\WP_Error $error): \WP_REST_Response {
        Security::logEvent('email_login_unreachable', ['error' => $error->get_error_message()]);
        return self::refusal(
            503,
            'unreachable',
            /* translators: %s: the network error message. */
            sprintf(__('WPOS could not be reached from this site: %s', 'ai-agent-for-wpos'), $error->get_error_message())
        );
    }
}
