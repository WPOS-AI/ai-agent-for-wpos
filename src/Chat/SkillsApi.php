<?php
/**
 * WPOS Skills API Class.
 *
 * Plugin-side REST surface for the user-facing Skills system.
 * Thin forwarder to the backend at {api_url}/api/skills/*. The browser
 * never sees the JWT — we mint/cache one server-side using the same
 * /api/license/token flow SettingsApi already uses for /api/license/usage.
 *
 * Auth model:
 *   - Browser → plugin: WP nonce (X-WP-Nonce) via Security::restPermissionCallback.
 *   - Plugin → backend: Bearer JWT (cached in transient 14m).
 *
 * Routes (all under /wpcursor/v1):
 *   GET    /skills                              → list
 *   GET    /skills/<name>                       → read SKILL.md (+ frontmatter + fileCount)
 *   POST   /skills                              → create (body: { name, body })
 *   POST   /skills-update                       → update SKILL.md
 *   POST   /skills-delete                       → delete entire skill
 *   GET    /skills/<name>/files                 → list every file in the skill folder
 *   GET    /skills/<name>/file?path=…           → read one file (text or binary stub)
 *   POST   /skills/<name>/file-write            → overwrite one file
 *   POST   /skills/<name>/file-create           → create a new file at the skill root
 *   POST   /skills/<name>/file-delete           → delete one file (not SKILL.md)
 *   POST   /skills/<name>/duplicate             → copy skill to "<name>-copy"
 *
 * Mutation verbs are all POST (not PUT/DELETE) — WP REST's POST is the
 * plugin's standard "any mutation" verb, matching ComposioApi precedent.
 * Built-in skills are read-only: write/create/delete return 403 with
 * "Built-in skills are read-only. Duplicate it to create an editable copy."
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

class SkillsApi {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    public static function init(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void {
        register_rest_route(self::REST_NAMESPACE, '/skills', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [self::class, 'listSkills'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [self::class, 'createSkill'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills/(?P<name>[a-z0-9][a-z0-9-]{0,63})', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getSkill'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args'                => [
                'name' => [
                    'validate_callback' => function ($value) {
                        return is_string($value) && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $value);
                    },
                ],
            ],
        ]);

        // POST instead of PUT — WP-REST POST is the plugin's standard mutation
        // verb (see composio-auth-configs-update for the precedent).
        register_rest_route(self::REST_NAMESPACE, '/skills-update', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'updateSkill'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills-delete', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'deleteSkill'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // -------- File-level routes (nested under a skill folder). --------
        $namePattern = '(?P<name>[a-z0-9][a-z0-9-]{0,63})';

        register_rest_route(self::REST_NAMESPACE, '/skills/' . $namePattern . '/files', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'listSkillFiles'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills/' . $namePattern . '/file', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getSkillFile'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills/' . $namePattern . '/file-write', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'writeSkillFile'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills/' . $namePattern . '/file-create', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'createSkillFile'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills/' . $namePattern . '/file-delete', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'deleteSkillFile'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/skills/' . $namePattern . '/duplicate', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'duplicateSkill'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);
    }

    // ------------------------------------------------------------------
    // Route handlers
    // ------------------------------------------------------------------

    public static function listSkills(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;

        return self::forward('GET', '/api/skills', null);
    }

    public static function getSkill(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;

        $name = (string) $request->get_param('name');
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }

        return self::forward('GET', '/api/skills/' . rawurlencode($name), null);
    }

    public static function createSkill(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;

        $body = $request->get_json_params();
        $name = isset($body['name']) ? (string) $body['name'] : '';
        $skillBody = isset($body['body']) ? (string) $body['body'] : '';

        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response([
                'error' => 'Invalid skill name. Use kebab-case: lowercase letters, digits and dashes only.',
            ], 400);
        }
        // 100KB cap mirrors backend
        if (strlen($skillBody) > 100 * 1024) {
            return new \WP_REST_Response(['error' => 'Skill body too large (max 100KB)'], 413);
        }

        return self::forward('POST', '/api/skills', [
            'name' => $name,
            'body' => $skillBody,
        ]);
    }

    public static function updateSkill(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;

        $body = $request->get_json_params();
        $name = isset($body['name']) ? (string) $body['name'] : '';
        $skillBody = isset($body['body']) ? (string) $body['body'] : '';

        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        if (strlen($skillBody) > 100 * 1024) {
            return new \WP_REST_Response(['error' => 'Skill body too large (max 100KB)'], 413);
        }

        return self::forward('PUT', '/api/skills/' . rawurlencode($name), [
            'body' => $skillBody,
        ]);
    }

    public static function deleteSkill(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;

        $body = $request->get_json_params();
        $name = isset($body['name']) ? (string) $body['name'] : '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }

        return self::forward('DELETE', '/api/skills/' . rawurlencode($name), null);
    }

    // ------------------------------------------------------------------
    // File-level handlers
    // ------------------------------------------------------------------

    public static function listSkillFiles(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;
        $name = (string) $request->get_param('name');
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        return self::forward('GET', '/api/skills/' . rawurlencode($name) . '/files', null);
    }

    public static function getSkillFile(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;
        $name = (string) $request->get_param('name');
        $relPath = (string) $request->get_param('path');
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        if ($relPath === '') {
            return new \WP_REST_Response(['error' => 'path required'], 400);
        }
        $endpoint = '/api/skills/' . rawurlencode($name) . '/file?path=' . rawurlencode($relPath);
        return self::forward('GET', $endpoint, null);
    }

    public static function writeSkillFile(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;
        $name = (string) $request->get_param('name');
        $body = $request->get_json_params();
        $relPath = isset($body['path']) ? (string) $body['path'] : '';
        $fileBody = isset($body['body']) ? (string) $body['body'] : '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        if ($relPath === '') {
            return new \WP_REST_Response(['error' => 'path required'], 400);
        }
        if (strlen($fileBody) > 100 * 1024) {
            return new \WP_REST_Response(['error' => 'File body too large (max 100KB)'], 413);
        }
        $endpoint = '/api/skills/' . rawurlencode($name) . '/file?path=' . rawurlencode($relPath);
        return self::forward('PUT', $endpoint, ['body' => $fileBody]);
    }

    public static function createSkillFile(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;
        $name = (string) $request->get_param('name');
        $body = $request->get_json_params();
        $relPath = isset($body['path']) ? (string) $body['path'] : '';
        $fileBody = isset($body['body']) ? (string) $body['body'] : '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        // Strict client-side name check (backend re-validates).
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/', $relPath)) {
            return new \WP_REST_Response([
                'error' => 'Invalid file name. Use letters, digits, dot, dash, underscore. No slashes.',
            ], 400);
        }
        if (strlen($fileBody) > 100 * 1024) {
            return new \WP_REST_Response(['error' => 'File body too large (max 100KB)'], 413);
        }
        return self::forward('POST', '/api/skills/' . rawurlencode($name) . '/file', [
            'path' => $relPath,
            'body' => $fileBody,
        ]);
    }

    public static function deleteSkillFile(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;
        $name = (string) $request->get_param('name');
        $body = $request->get_json_params();
        $relPath = isset($body['path']) ? (string) $body['path'] : '';
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        if ($relPath === '') {
            return new \WP_REST_Response(['error' => 'path required'], 400);
        }
        $endpoint = '/api/skills/' . rawurlencode($name) . '/file?path=' . rawurlencode($relPath);
        return self::forward('DELETE', $endpoint, null);
    }

    public static function duplicateSkill(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) return $verified;
        $name = (string) $request->get_param('name');
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name)) {
            return new \WP_REST_Response(['error' => 'Invalid skill name'], 400);
        }
        // Empty JSON body so wp_remote_request sets Content-Type and Express
        // populates req.body (the route ignores it but a missing body would
        // pop a warning in some middleware). null would skip Content-Type
        // entirely — keep the explicit {} for clarity.
        return self::forward('POST', '/api/skills/' . rawurlencode($name) . '/duplicate', new \stdClass());
    }

    // ------------------------------------------------------------------
    // Backend transport — Bearer JWT via /api/license/token (cached 14m).
    // ------------------------------------------------------------------

    private static function forward(string $method, string $endpoint, $payload) {
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return new \WP_REST_Response(['error' => 'Backend API URL not configured.'], 502);
        }

        $token = self::getOrFetchConnectionToken();
        if (is_wp_error($token)) {
            $data = $token->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 502;
            return new \WP_REST_Response(['error' => $token->get_error_message()], $status);
        }

        $url = rtrim($apiUrl, '/') . $endpoint;
        $args = [
            'method'    => $method,
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Accept'             => 'application/json',
                'Authorization'      => 'Bearer ' . $token,
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
        ];
        if ($payload !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($payload);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            return new \WP_REST_Response(['error' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        // On 401 invalidate the cached token so the next request re-mints.
        if ($code === 401) {
            delete_transient('wpos_connection_token_' . get_current_user_id());
        }
        $rawBody = wp_remote_retrieve_body($response);
        $decoded = json_decode($rawBody, true);
        return new \WP_REST_Response(
            is_array($decoded) ? $decoded : ['raw' => $rawBody],
            $code ?: 500
        );
    }

    /**
     * Get a cached JWT, fetching from /api/license/token if missing/expired.
     *
     * Identical flow to SettingsApi::getOrFetchConnectionToken — kept inline
     * to avoid coupling SkillsApi to the rest of SettingsApi. The 14-minute
     * cache window matches the backend's 15-minute JWT TTL.
     */
    private static function getOrFetchConnectionToken() {
        $userId = get_current_user_id();
        $cached = get_transient('wpos_connection_token_' . $userId);
        if ($cached) return $cached;

        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return new \WP_Error(
                'wpos_no_license',
                __('No license key configured.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                __('Backend API URL not configured.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $currentUser = wp_get_current_user();
        $resp = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/token', [
            'timeout'   => 10,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'       => 'application/json',
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
            'body' => wp_json_encode([
                'licenseKey' => $licenseKey,
                'siteUrl'    => home_url(),
                'userId'     => $userId,
                'userEmail'  => $currentUser->user_email,
                'userName'   => $currentUser->display_name,
            ]),
        ]);

        if (is_wp_error($resp)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                $resp->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($resp);
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code !== 200 || empty($body['token'])) {
            return new \WP_Error(
                'wpos_token_error',
                __('Could not obtain backend authentication token.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        set_transient('wpos_connection_token_' . $userId, $body['token'], 14 * MINUTE_IN_SECONDS);
        return $body['token'];
    }
}
