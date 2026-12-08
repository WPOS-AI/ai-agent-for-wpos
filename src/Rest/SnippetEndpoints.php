<?php
/**
 * Snippet REST Endpoints
 *
 * Provides REST API for snippet CRUD operations.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Core\Edition;
use WPOS\Core\Plugin;
use WPOS\Database\SnippetRepository;
use WPOS\Database\SnippetRunRepository;
use WPOS\Database\FileRevisionRepository;
use WPOS\Security\CodeValidator;
use WPOS\Snippet\HookTiming;
use WPOS\Snippet\OneShotExecutor;
use WPOS\Snippet\SnippetHooks;
use WPOS\Chat\Security;

/**
 * REST API for snippet operations
 */
class SnippetEndpoints {

    /**
     * API namespace
     */
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * How many code-edit revisions to keep per snippet.
     */
    private const MAX_REVISIONS_PER_SNIPPET = SnippetRepository::MAX_REVISIONS;

    /**
     * Repository instance
     */
    private SnippetRepository $repository;

    /**
     * Revision repository — shared with FileEditorEndpoints (src/Rest/FileEditorEndpoints.php).
     * A snippet's history is keyed "snippet:{id}" in the same table real
     * on-disk files use, keyed by their relative path; both are just "a
     * string identity with content snapshots", so one table covers both.
     */
    private FileRevisionRepository $revisions;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = new SnippetRepository();
        $this->revisions = new FileRevisionRepository();
    }

    /**
     * The revision-table key for a snippet's code history.
     *
     * @param int $id Snippet ID
     * @return string
     */
    private static function revisionKey(int $id): string {
        return SnippetRepository::revisionKey($id);
    }

    /**
     * Add a warning to a save response when the code changed but its
     * revision could not be written (SnippetRepository::update() snapshots).
     *
     * @param array $response Response body
     * @return array
     */
    private function withRevisionWarning(array $response): array {
        if ($this->repository->lastRevisionSaved() === false) {
            $response['revision_warning'] = 'Saved, but the previous code could not be kept as a revision, so this edit cannot be undone from history.';
        }
        return $response;
    }

    /**
     * Register the REST API routes
     * Note: This should be called during rest_api_init action.
     */
    public function register(): void {
        // Call registerRoutes directly since we're already inside rest_api_init
        $this->registerRoutes();
    }

    /**
     * Register all snippet routes
     */
    public function registerRoutes(): void {
        // Snippet CRUD
        register_rest_route(
            self::NAMESPACE,
            '/snippets',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'listSnippets'],
                    'permission_callback' => [$this, 'checkPermission'],
                ],
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'createSnippet'],
                    'permission_callback' => [$this, 'checkPermission'],
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'getSnippet'],
                    'permission_callback' => [$this, 'checkPermission'],
                ],
                [
                    'methods'             => 'PUT',
                    'callback'            => [$this, 'updateSnippet'],
                    'permission_callback' => [$this, 'checkPermission'],
                ],
                [
                    'methods'             => 'DELETE',
                    'callback'            => [$this, 'deleteSnippet'],
                    'permission_callback' => [$this, 'checkPermission'],
                ],
            ]
        );

        // PG-100: put back the code of a snippet the current key can't read,
        // proven by its sha256 matching the stored code_hash.
        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/restore-code',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'restoreUnreadableCode'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // PG-100: delete switched-off snippets whose code can't be read
        // (dry run unless dry_run is false).
        register_rest_route(
            self::NAMESPACE,
            '/snippets/unreadable/delete',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'deleteUnreadableSnippets'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // Snippet operations
        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/toggle',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'toggleSnippet'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/duplicate',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'duplicateSnippet'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // Code-edit version history
        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/revisions',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'listSnippetRevisions'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/revisions/(?P<revision_id>\d+)/restore',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'restoreSnippetRevision'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // Validation endpoints
        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/validate',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'validateExistingSnippet'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/validate',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'validateCode'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // Utility endpoints
        register_rest_route(
            self::NAMESPACE,
            '/snippets/hooks',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getAvailableHooks'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/checksums',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getChecksums'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/name-exists',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'checkNameExists'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // Replace in snippet code (search-based)
        register_rest_route(
            self::NAMESPACE,
            '/snippets/(?P<id>\d+)/replace-code',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'replaceInSnippetCode'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        // One-shot execution — runs code once, persists nothing but the audit record.
        // Full edition only (php_exec): the free edition runs no PHP.
        if (Edition::allows('php_exec')) {
            register_rest_route(
                self::NAMESPACE,
                '/snippets/execute-once',
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'executeOnce'],
                    'permission_callback' => [$this, 'checkPermission'],
                ]
            );
        }

        // Execution audit log
        register_rest_route(
            self::NAMESPACE,
            '/snippets/runs',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'listRuns'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/snippets/runs/(?P<uuid>[a-f0-9\-]{36})',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getRun'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );
    }

    /**
     * Execute PHP once and discard it.
     *
     * The code never touches the snippets table — see OneShotExecutor for why.
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function executeOnce(\WP_REST_Request $request): \WP_REST_Response {
        if (!Edition::allows('php_exec')) {
            return self::phpUnavailable();
        }
        $body = $request->get_json_params();
        $code = $body['code'] ?? '';

        if (empty($code)) {
            return new \WP_REST_Response(['error' => 'Code is required'], 400);
        }

        if (empty($body['description'])) {
            return new \WP_REST_Response(
                ['error' => 'A description is required — it is what makes the audit record readable later.'],
                400
            );
        }

        $executor = Plugin::instance()->get(OneShotExecutor::class);

        $result = $executor->execute($code, [
            'description'    => $body['description'],
            'trigger_source' => $this->resolveTriggerSource($request),
            'trigger_actor'  => $body['actor'] ?? null,
        ]);

        // A snippet that threw is still a completed API call — the caller needs
        // the audit details, not a transport-level error. Only refusals to run
        // at all (validation, audit failure) are 4xx.
        $httpStatus = 200;
        if (!$result['success'] && empty($result['run_uuid'])) {
            $httpStatus = 400;
        }

        return new \WP_REST_Response($result, $httpStatus);
    }

    /**
     * List execution audit records
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function listRuns(\WP_REST_Request $request): \WP_REST_Response {
        $repository = Plugin::instance()->get(SnippetRunRepository::class);

        // Close out anything the host killed mid-run before reporting state.
        $repository->markAbandoned();

        $runs = $repository->getAll([
            'status'     => $request->get_param('status'),
            'kind'       => $request->get_param('kind'),
            'snippet_id' => $request->get_param('snippet_id'),
            'limit'      => $request->get_param('limit') ?? 50,
            'offset'     => $request->get_param('offset') ?? 0,
        ]);

        // The list view omits code and ledger — they can be large, and the
        // detail endpoint is one call away.
        $summaries = array_map(
            function ($run) {
                unset($run['code'], $run['changes'], $run['output'], $run['return_value']);
                return $run;
            },
            $runs
        );

        return new \WP_REST_Response([
            'runs'  => $summaries,
            'total' => $repository->count([
                'status' => $request->get_param('status'),
                'kind'   => $request->get_param('kind'),
            ]),
        ]);
    }

    /**
     * Get one execution audit record in full
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function getRun(\WP_REST_Request $request): \WP_REST_Response {
        $repository = Plugin::instance()->get(SnippetRunRepository::class);
        $run        = $repository->getByUuid((string) $request->get_param('uuid'));

        if (!$run) {
            return new \WP_REST_Response(['error' => 'Run not found'], 404);
        }

        return new \WP_REST_Response($run);
    }

    /**
     * Work out who triggered this request for the audit record
     *
     * @param \WP_REST_Request $request Request object
     * @return string
     */
    private function resolveTriggerSource(\WP_REST_Request $request): string {
        if (!empty($request->get_header('X-MCP-API-Key')) || !empty($request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN))) {
            return 'agent';
        }

        if (!empty($request->get_header('X-WP-Nonce'))) {
            return 'admin_ui';
        }

        return 'agent';
    }

    /**
     * Check if the request is authorized
     *
     * @param \WP_REST_Request $request Request object
     * @return bool|\WP_Error
     */
    public function checkPermission(\WP_REST_Request $request) {
        $method = $request->get_method();

        // Feature-gating: POST/PUT require license. Turning a snippet on/off and
        // deleting one never do: an admin must always be able to stop or remove
        // code that is running on the site, licence or not. The free edition
        // gates no snippet writes: its JS/CSS snippets run locally and never
        // call the service (WordPress.org guideline 5, decision D3).
        if (in_array($method, ['POST', 'PUT', 'DELETE'], true) && !self::isLicenceFreeAction($request) && !Edition::isFree()) {
            if (!Security::hasValidLicense()) {
                return new \WP_Error(
                    'license_required',
                    'Creating and modifying snippets requires a valid license.',
                    ['status' => 402]
                );
            }

            // Verify domain lock
            $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent(
                    'domain_lock_blocked_snippet_modification',
                    [
                        'code'   => $domainCheck['code'],
                        'ip'     => Security::getClientIp(),
                        'method' => $method,
                    ]
                );

                return new \WP_Error(
                    'domain_lock_failed',
                    $domainCheck['message'],
                    ['status' => 403]
                );
            }
        }

        // Check for WordPress nonce (admin UI requests)
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('manage_options')) {
                return self::userMayWriteCode($request);
            }
        }

        // Check for API key (MCP server requests)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        // Check for signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        // Allow logged-in admin users
        if (current_user_can('manage_options')) {
            return self::userMayWriteCode($request);
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /**
     * A snippet is JavaScript or CSS printed on the site, so a person writing
     * one needs unfiltered_html, as in the admin-ajax path (AjaxHandler). A
     * multisite sub-site admin, or any site with DISALLOW_UNFILTERED_HTML,
     * must not store script through REST either. Reads, toggles and deletes
     * stay open to administrators.
     *
     * @return bool|\WP_Error
     */
    private static function userMayWriteCode(\WP_REST_Request $request) {
        $method = $request->get_method();
        if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)
            || preg_match('#/snippets/(\d+/toggle|unreadable/delete|validate)$#', (string) $request->get_route())
            || current_user_can('unfiltered_html')) {
            return true;
        }
        return new \WP_Error(
            'wpos_unfiltered_html_required',
            __('Saving snippet code requires the unfiltered_html capability.', 'ai-agent-for-wpos'),
            ['status' => 403]
        );
    }

    /**
     * Whether this edition refuses to create or change the given PHP snippet.
     * The free edition runs no PHP (decision D3): PHP snippets can be listed,
     * toggled and deleted there, but not created or edited.
     *
     * @param array      $snippet Stored snippet row
     * @param array|null $body    Request body that may change the language
     */
    private static function refusesPhp(array $snippet, ?array $body = null): bool {
        if (Edition::allows('php_exec')) {
            return false;
        }
        $language = is_array($body) && isset($body['language']) ? $body['language'] : null;

        return ($snippet['language'] ?? 'php') === 'php' || $language === 'php';
    }

    /**
     * The answer for a PHP snippet request in an edition without the PHP runtime.
     */
    private static function phpUnavailable(): \WP_REST_Response {
        return new \WP_REST_Response(
            [
                'error' => __('PHP snippets are not available in this edition.', 'ai-agent-for-wpos'),
                'code'  => 'php_snippets_unavailable',
            ],
            403
        );
    }

    /**
     * Toggle and delete are never licence-gated (they only stop or remove code).
     *
     * In the free (WordPress.org) edition nothing here is: JS/CSS snippets run
     * entirely on this site, and guideline 5 forbids locking a local feature
     * behind a licence. The capability checks below still apply.
     */
    private static function isLicenceFreeAction(\WP_REST_Request $request): bool {
        if (Edition::isFree()) {
            return true;
        }
        if ($request->get_method() === 'DELETE') {
            return true;
        }
        $route = (string) $request->get_route();

        return (bool) preg_match('#/snippets/(\d+/toggle|unreadable/delete)$#', $route);
    }

    /**
     * Verify a signed request token from the backend
     *
     * @param string $token Token to verify
     * @return bool
     */
    private function verifyRequestToken(string $token): bool {
        try {
            $decoded = json_decode(base64_decode($token), true);
            if (!$decoded || !isset($decoded['timestamp'], $decoded['nonce'], $decoded['signature'])) {
                return false;
            }

            $age = time() - (int) $decoded['timestamp'];
            if ($age < 0 || $age > 300) {
                return false;
            }

            $siteId    = get_option('wpos_site_id', '');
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
     * List all snippets
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function listSnippets(\WP_REST_Request $request): \WP_REST_Response {
        $snippets = $this->repository->getAll();

        // Don't expose raw code in list view for security
        $result = array_map(
            function ($snippet) {
                // Remove code from list view
                $item = $snippet;
                $item['hook_timing_warnings'] = self::hookTimingWarnings($snippet);
                unset($item['code']);
                return $item;
            },
            $snippets
        );

        // PG-100: unreadable snippets are counted up front, so a caller that
        // only skims the list still sees them.
        $unreadable = array_values(array_filter($result, static fn ($s) => !empty($s['decrypt_failed'])));

        return new \WP_REST_Response(
            [
                'snippets'   => $result,
                'total'      => count($result),
                'unreadable' => [
                    'active'   => count(array_filter($unreadable, static fn ($s) => !empty($s['is_active']))),
                    'inactive' => count(array_filter($unreadable, static fn ($s) => empty($s['is_active']))),
                ],
            ]
        );
    }

    /**
     * PG-100. Restore an unreadable snippet's code under the current key when
     * the submitted code is the code that was saved (sha256 = code_hash).
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function restoreUnreadableCode(\WP_REST_Request $request): \WP_REST_Response {
        $id   = (int) $request->get_param('id');
        $body = $request->get_json_params();
        $code = is_array($body) && isset($body['code']) && is_string($body['code']) ? $body['code'] : '';

        if (!Edition::allows('php_exec')) {
            $snippet = $this->repository->getById($id);
            if (is_array($snippet) && self::refusesPhp($snippet)) {
                return self::phpUnavailable();
            }
        }

        $status = $this->repository->restoreUnreadableCode($id, $code);
        return self::restoreResponse($status);
    }

    /**
     * The REST answer for a SnippetRepository::restoreUnreadableCode() status.
     */
    private static function restoreResponse(string $status): \WP_REST_Response {
        switch ($status) {
            case 'restored':
                return new \WP_REST_Response([
                    'success'  => true,
                    'restored' => true,
                    'message'  => 'Snippet code restored under the current encryption key. Its active state is unchanged.',
                ]);
            case 'not_found':
                return new \WP_REST_Response(['error' => 'Snippet not found'], 404);
            case 'not_unreadable':
                return new \WP_REST_Response(['error' => 'This snippet\'s code reads fine; save it normally to change it.', 'code' => 'not_unreadable'], 409);
            case 'no_hash':
                return new \WP_REST_Response(['error' => 'This snippet has no stored code_hash to prove the code against; save it normally.', 'code' => 'no_hash'], 409);
            case 'invalid':
                return new \WP_REST_Response(['error' => 'That code no longer passes code validation and was not restored.', 'code' => 'invalid'], 422);
            case 'hash_mismatch':
                return new \WP_REST_Response(['error' => 'The SHA-256 of the code sent does not match the snippet\'s code_hash, so it is not the code that was saved.', 'code' => 'hash_mismatch'], 422);
            default:
                return new \WP_REST_Response(['error' => 'The code could not be stored (no usable encryption key, or the write failed).', 'code' => 'restore_failed'], 500);
        }
    }

    /**
     * PG-100. Delete the switched-off snippets whose code can't be read.
     * A dry run (the default) only lists them.
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function deleteUnreadableSnippets(\WP_REST_Request $request): \WP_REST_Response {
        $body   = $request->get_json_params();
        $dryRun = !(is_array($body) && array_key_exists('dry_run', $body) && in_array($body['dry_run'], [false, 0, '0', 'false'], true));

        return new \WP_REST_Response($this->repository->deleteUnreadableInactive($dryRun));
    }

    /**
     * Get a single snippet
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function getSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $id      = (int) $request->get_param('id');
        $snippet = $this->repository->getById($id);

        if (!$snippet) {
            return new \WP_REST_Response(
                ['error' => 'Snippet not found'],
                404
            );
        }

        // Generate line-numbered version of code
        $codeLines = $this->generateLineNumberedArray($snippet['code'] ?? '');

        // Add line-numbered array to response
        $snippet['code_lines'] = $codeLines;

        // Saved before this check existed, or hooked too early: say so on read.
        $snippet['hook_timing_warnings'] = self::hookTimingWarnings($snippet);

        return new \WP_REST_Response($snippet);
    }

    /**
     * Create a new snippet
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function createSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $body = $request->get_json_params();

        // Validate required fields
        if (empty($body['name']) || empty($body['title']) || empty($body['code'])) {
            return new \WP_REST_Response(
                ['error' => 'Name, title, and code are required'],
                400
            );
        }

        // Validate language
        $language = $body['language'] ?? 'php';
        if (!in_array($language, SnippetRepository::VALID_LANGUAGES, true)) {
            return new \WP_REST_Response(
                ['error' => 'Invalid language. Must be: php, javascript, or css'],
                400
            );
        }

        if ($language === 'php' && !Edition::allows('php_exec')) {
            return self::phpUnavailable();
        }

        // Validate execution type
        $executionType = $body['execution_type'] ?? 'shortcode';
        if (!in_array($executionType, SnippetRepository::VALID_EXECUTION_TYPES, true)) {
            return new \WP_REST_Response(
                ['error' => 'Invalid execution_type. Must be: global, shortcode, or manual'],
                400
            );
        }

        // Validate code security
        $validation = CodeValidator::validate($body['code'], $language);
        if (!$validation['valid']) {
            return new \WP_REST_Response(
                [
                    'error'              => 'Code validation failed',
                    'validation_errors'  => $validation['errors'],
                    'validation_warnings' => $validation['warnings'] ?? [],
                ],
                400
            );
        }

        // Check if name already exists
        if ($this->repository->nameExists($body['name'])) {
            return new \WP_REST_Response(
                ['error' => "Snippet name '{$body['name']}' already exists"],
                409
            );
        }

        // Create snippet
        $snippetId = $this->repository->create(
            [
                'name'           => $body['name'],
                'title'          => $body['title'],
                'description'    => $body['description'] ?? '',
                'language'       => $language,
                'code'           => $body['code'],
                'execution_type' => $executionType,
                'hook_name'      => $body['hook_name'] ?? '',
                'hook_priority'  => $body['hook_priority'] ?? 10,
                'is_active'      => $body['is_active'] ?? 0,
            ]
        );

        if ($snippetId === false && $this->repository->lastCreateWasDuplicate()) {
            return new \WP_REST_Response(
                ['error' => "Snippet name '{$body['name']}' already exists"],
                409
            );
        }

        if ($snippetId === false) {
            return new \WP_REST_Response(
                ['error' => 'Failed to create snippet'],
                500
            );
        }

        // Advisory only (PG-093): a hook that has already fired when snippets
        // load saves fine and then never runs, so say so now.
        $hookWarnings = self::hookTimingWarnings(
            [
                'code'           => $body['code'],
                'language'       => $language,
                'execution_type' => $executionType,
                'hook_name'      => $body['hook_name'] ?? '',
                'hook_priority'  => $body['hook_priority'] ?? 10,
            ]
        );

        return new \WP_REST_Response(
            [
                'success'              => true,
                'snippet_id'           => $snippetId,
                // The name as stored (sanitized), which is what lookups match.
                'name'                 => SnippetRepository::storedName((string) $body['name']),
                'validation_warnings'  => array_merge($validation['warnings'] ?? [], $hookWarnings),
                'hook_timing_warnings' => $hookWarnings,
            ],
            201
        );
    }

    /**
     * Update an existing snippet
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function updateSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $id   = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(
                ['error' => 'Snippet not found'],
                404
            );
        }

        if (self::refusesPhp($snippet, $body)) {
            return self::phpUnavailable();
        }

        // If code is being updated, validate it
        $warnings = [];
        if (isset($body['code'])) {
            $language   = $body['language'] ?? $snippet['language'];
            $validation = CodeValidator::validate($body['code'], $language);

            if (!$validation['valid']) {
                return new \WP_REST_Response(
                    [
                        'error'             => 'Code validation failed',
                        'validation_errors' => $validation['errors'],
                    ],
                    400
                );
            }

            $warnings = $validation['warnings'] ?? [];
            // The pre-edit code is kept as a revision by repository->update()
            // when the code actually changes.
        }

        // Validate language if changing
        if (isset($body['language']) && !in_array($body['language'], SnippetRepository::VALID_LANGUAGES, true)) {
            return new \WP_REST_Response(
                ['error' => 'Invalid language'],
                400
            );
        }

        // Validate execution type if changing
        if (isset($body['execution_type']) && !in_array($body['execution_type'], SnippetRepository::VALID_EXECUTION_TYPES, true)) {
            return new \WP_REST_Response(
                ['error' => 'Invalid execution_type'],
                400
            );
        }

        /* PG-100: re-saving the same code over a snippet the current key
           can't read (its sha256 matches code_hash) restores it under the
           current key without counting as an edit: active state, error count
           and modified time stay. Other fields in the body still apply. */
        if (!empty($snippet['decrypt_failed']) && isset($body['code']) && is_string($body['code'])
            && (!isset($body['language']) || $body['language'] === $snippet['language'])
            && (string) ($snippet['code_hash'] ?? '') !== ''
            && CodeValidator::verifyHash($body['code'], (string) $snippet['code_hash'])) {
            $status = $this->repository->restoreUnreadableCode($id, $body['code']);
            if ($status !== 'restored') {
                return self::restoreResponse($status);
            }
            $rest = array_diff_key($body, array_flip(['code', 'language']));
            if ($rest !== []) {
                $this->repository->update($id, $rest);
            }
            return new \WP_REST_Response([
                'success'  => true,
                'restored' => true,
                'message'  => 'Same code as saved: restored under the current encryption key. Its active state is unchanged.',
            ]);
        }

        $result = $this->repository->update($id, $body);

        // Judge the snippet as it now stands: the body may change only the
        // hook, only the code, or both.
        $hookWarnings = self::hookTimingWarnings(array_merge($snippet, array_intersect_key(
            is_array($body) ? $body : [],
            array_flip(['code', 'language', 'execution_type', 'hook_name', 'hook_priority'])
        )));

        return new \WP_REST_Response(
            $this->withRevisionWarning([
                'success'              => $result,
                'message'              => $result ? 'Snippet updated' : 'Failed to update snippet',
                'validation_warnings'  => array_merge($warnings, $hookWarnings),
                'hook_timing_warnings' => $hookWarnings,
            ])
        );
    }

    /**
     * List a snippet's code-edit revisions (metadata only, not content).
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function listSnippetRevisions(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int) $request->get_param('id');

        $revisions = $this->revisions->getRevisions(self::revisionKey($id), self::MAX_REVISIONS_PER_SNIPPET);
        foreach ($revisions as &$revision) {
            $user = $revision['created_by'] ? get_userdata($revision['created_by']) : null;
            $revision['created_by_name'] = $user ? $user->display_name : null;
        }
        unset($revision);

        return new \WP_REST_Response(['revisions' => $revisions], 200);
    }

    /**
     * Restore a snippet's code to a prior revision. The current code is
     * snapshotted first, so a restore is itself undoable. Re-validates the
     * restored code the same way a normal save does — an old revision saved
     * under looser rules should not bypass today's blocklist.
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function restoreSnippetRevision(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int) $request->get_param('id');
        $revisionId = (int) $request->get_param('revision_id');

        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(['error' => 'Snippet not found'], 404);
        }

        if (self::refusesPhp($snippet)) {
            return self::phpUnavailable();
        }

        $revision = $this->revisions->getRevision($revisionId);
        if ($revision === null || $revision['file_path'] !== self::revisionKey($id)) {
            return new \WP_REST_Response(['error' => 'Revision not found'], 404);
        }

        // PHP revisions are stored encrypted; older rows are plaintext.
        $code = SnippetRepository::decodeRevisionContent((string) $revision['content']);
        if ($code === '') {
            return new \WP_REST_Response(
                ['error' => 'That revision can no longer be decrypted (the site encryption key changed) and was not restored'],
                409
            );
        }

        $validation = CodeValidator::validate($code, $snippet['language']);
        if (!$validation['valid']) {
            return new \WP_REST_Response(
                [
                    'error'             => 'That revision no longer passes code validation and was not restored',
                    'validation_errors' => $validation['errors'],
                ],
                422
            );
        }

        // repository->update() snapshots the current code first.
        $result = $this->repository->update($id, ['code' => $code]);

        return new \WP_REST_Response(
            $this->withRevisionWarning([
                'success' => $result,
                'message' => $result ? 'Snippet restored' : 'Failed to restore snippet',
                'code'    => $code,
            ])
        );
    }

    /**
     * Delete a snippet
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function deleteSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int) $request->get_param('id');

        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(
                ['error' => 'Snippet not found'],
                404
            );
        }

        $result = $this->repository->delete($id);

        return new \WP_REST_Response(
            [
                'success' => $result,
                'message' => $result ? 'Snippet deleted' : 'Failed to delete snippet',
            ]
        );
    }

    /**
     * Toggle snippet active status
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function toggleSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $id   = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(
                ['error' => 'Snippet not found'],
                404
            );
        }

        $active = isset($body['active']) ? (bool) $body['active'] : !$snippet['is_active'];
        $result = $this->repository->toggleActive($id, $active);

        return new \WP_REST_Response(
            [
                'success' => $result,
                'active'  => $active,
                'message' => $result
                    ? ($active ? 'Snippet activated' : 'Snippet deactivated')
                    : 'Failed to toggle snippet',
            ]
        );
    }

    /**
     * Duplicate a snippet
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function duplicateSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int) $request->get_param('id');

        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(
                ['error' => 'Snippet not found'],
                404
            );
        }

        if (self::refusesPhp($snippet)) {
            return self::phpUnavailable();
        }

        $newId = $this->repository->duplicate($id);

        if ($newId === false) {
            return new \WP_REST_Response(
                ['error' => 'Failed to duplicate snippet'],
                500
            );
        }

        return new \WP_REST_Response(
            [
                'success'    => true,
                'snippet_id' => $newId,
                'message'    => 'Snippet duplicated',
            ],
            201
        );
    }

    /**
     * Validate code before saving
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function validateCode(\WP_REST_Request $request): \WP_REST_Response {
        $body = $request->get_json_params();

        if (empty($body['code']) || empty($body['language'])) {
            return new \WP_REST_Response(
                ['error' => 'Code and language are required'],
                400
            );
        }

        if (!in_array($body['language'], SnippetRepository::VALID_LANGUAGES, true)) {
            return new \WP_REST_Response(
                ['error' => 'Invalid language'],
                400
            );
        }

        $validation = CodeValidator::validate($body['code'], $body['language']);

        // execution_type / hook_name / hook_priority are optional here; without
        // them only the checks that hold for every snippet apply.
        $hookWarnings = self::hookTimingWarnings($body);

        return new \WP_REST_Response(
            [
                'valid'    => $validation['valid'],
                'errors'   => $validation['errors'],
                'warnings' => array_merge($validation['warnings'] ?? [], $hookWarnings),
            ]
        );
    }

    /**
     * Validate an existing snippet
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function validateExistingSnippet(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int) $request->get_param('id');

        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(
                ['error' => 'Snippet not found'],
                404
            );
        }

        $validation = CodeValidator::validate($snippet['code'], $snippet['language']);

        return new \WP_REST_Response(
            [
                'snippet_id' => $id,
                'valid'      => $validation['valid'],
                'errors'     => $validation['errors'],
                'warnings'   => array_merge($validation['warnings'] ?? [], self::hookTimingWarnings($snippet)),
            ]
        );
    }

    /**
     * Get available WordPress hooks for global execution
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function getAvailableHooks(\WP_REST_Request $request): \WP_REST_Response {
        return new \WP_REST_Response(
            [
                'hooks' => SnippetHooks::getAvailableHooks(),
            ]
        );
    }

    /**
     * Check if a snippet name already exists
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function checkNameExists(\WP_REST_Request $request): \WP_REST_Response {
        $name      = $request->get_param('name');
        $excludeId = $request->get_param('exclude_id');

        if (empty($name)) {
            return new \WP_REST_Response(
                ['error' => 'Name parameter is required'],
                400
            );
        }

        $exists = $this->repository->nameExists(
            sanitize_key($name),
            $excludeId ? (int) $excludeId : null
        );

        return new \WP_REST_Response(
            [
                'exists' => $exists,
                'name'   => $name,
            ]
        );
    }

    /**
     * Hooks in this snippet that will already have fired when it runs (PG-093).
     *
     * @param array $snippet Snippet row or request body (code, language,
     *                       execution_type, hook_name, hook_priority).
     * @return string[]
     */
    private static function hookTimingWarnings(array $snippet): array {
        $priority = $snippet['hook_priority'] ?? null;

        return HookTiming::warnings(
            is_string($snippet['code'] ?? null) ? $snippet['code'] : '',
            is_string($snippet['language'] ?? null) ? $snippet['language'] : 'php',
            is_string($snippet['execution_type'] ?? null) ? $snippet['execution_type'] : '',
            is_string($snippet['hook_name'] ?? null) ? $snippet['hook_name'] : '',
            is_numeric($priority) ? (int) $priority : null
        );
    }

    /**
     * Generate line-numbered array from code string
     *
     * @param string $code Code content
     * @return array Array of {line, content} objects
     */
    private function generateLineNumberedArray(string $code): array
    {
        if (empty($code)) {
            return [];
        }

        $lines = explode("\n", $code);
        $result = [];

        foreach ($lines as $index => $line) {
            $result[] = [
                'line' => $index + 1,
                'content' => $line,
            ];
        }

        return $result;
    }

    /**
     * Get checksums for all snippets (efficient conflict detection).
     *
     * Returns { name: { id, checksum, updated_at } } for each snippet.
     * Checksum is deterministic SHA256 over the same fields as the JS implementation.
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function getChecksums(\WP_REST_Request $request): \WP_REST_Response {
        $snippets = $this->repository->getAll();
        $checksums = [];

        foreach ($snippets as $snippet) {
            $checksum = $this->calculateSnippetChecksum($snippet);
            $checksums[$snippet['name']] = [
                'id'         => (int) $snippet['id'],
                'checksum'   => $checksum,
                'updated_at' => $snippet['updated_at'] ?? null,
            ];
        }

        return new \WP_REST_Response($checksums);
    }

    /**
     * Calculate deterministic checksum for a snippet.
     * MUST match the JS implementation in snippetFileManager.calculateSnippetChecksum()
     *
     * @param array $snippet Snippet data array
     * @return string 16-char hex checksum
     */
    private function calculateSnippetChecksum(array $snippet): string {
        $data = [
            'name'           => $snippet['name'] ?? '',
            'title'          => $snippet['title'] ?? '',
            'description'    => $snippet['description'] ?? '',
            'language'       => $snippet['language'] ?? 'php',
            'execution_type' => $snippet['execution_type'] ?? 'shortcode',
            'hook_name'      => $snippet['hook_name'] ?? '',
            'hook_priority'  => (int) ($snippet['hook_priority'] ?? 10),
            'is_active'      => (bool) ($snippet['is_active'] ?? false),
            'code'           => $snippet['code'] ?? '',
        ];

        // json_encode with no flags matches JSON.stringify behavior for ASCII data
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);

        return substr($hash, 0, 16);
    }

    /**
     * Replace text in snippet code using search and replace (no line numbers needed)
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response
     */
    public function replaceInSnippetCode(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        // Get current snippet
        $snippet = $this->repository->getById($id);
        if (!$snippet) {
            return new \WP_REST_Response(['error' => 'Snippet not found'], 404);
        }
        if (self::refusesPhp($snippet)) {
            return self::phpUnavailable();
        }

        // Validate required parameters
        $search = $body['search'] ?? '';
        $replace = $body['replace'] ?? '';
        $context = $body['context'] ?? null;
        $occurrence = (int)($body['occurrence'] ?? 1);
        $replaceAll = (bool)($body['replace_all'] ?? false);

        if (empty($search)) {
            return new \WP_REST_Response(['error' => 'Search text is required'], 400);
        }

        // BUG-006 FIX: Prevent no-op replacements
        if ($search === $replace) {
            return new \WP_REST_Response([
                'error' => 'Search and replace are identical - no changes would be made',
                'search' => $search,
                'replace' => $replace
            ], 400);
        }

        if ($occurrence < 1 && !$replaceAll) {
            return new \WP_REST_Response(['error' => 'Occurrence must be >= 1'], 400);
        }

        $oldCode = $snippet['code'] ?? '';

        // If no code, nothing to replace
        if (empty($oldCode)) {
            return new \WP_REST_Response(['error' => 'Snippet has no code'], 400);
        }

        // Find all occurrences of search text
        $searchPattern = '/' . preg_quote($search, '/') . '/';
        $allMatches = [];
        preg_match_all($searchPattern, $oldCode, $allMatches, PREG_OFFSET_CAPTURE);

        if (empty($allMatches[0])) {
            return new \WP_REST_Response([
                'error' => 'Search text not found in code',
                'search' => $search
            ], 400);
        }

        $totalOccurrences = count($allMatches[0]);

        // BUG-002 FIX: If context provided, find occurrence nearest to context
        if ($context !== null && !empty($context) && !$replaceAll) {
            $contextPos = strpos($oldCode, $context);
            if ($contextPos === false) {
                return new \WP_REST_Response([
                    'error' => 'Context text not found in code',
                    'context' => $context
                ], 400);
            }

            // Find the occurrence closest to context position
            $closestOccurrence = 1;
            $minDistance = PHP_INT_MAX;

            foreach ($allMatches[0] as $index => $match) {
                $matchPos = $match[1];
                $distance = abs($matchPos - $contextPos);

                if ($distance < $minDistance) {
                    $minDistance = $distance;
                    $closestOccurrence = $index + 1; // 1-indexed
                }
            }

            // Verify the closest match is within 500 characters
            if ($minDistance > 500) {
                return new \WP_REST_Response([
                    'error' => "Nearest occurrence is {$minDistance} chars from context (max 500). Context may not be unique enough.",
                    'distance' => $minDistance,
                    'context' => $context
                ], 400);
            }

            // Override occurrence with the context-based selection
            $occurrence = $closestOccurrence;
        }

        // BUG-004 FIX: Check if occurrence is in range
        if (!$replaceAll && $occurrence > $totalOccurrences) {
            return new \WP_REST_Response([
                'error' => "Occurrence {$occurrence} not found - only {$totalOccurrences} occurrence(s) exist",
                'occurrence_requested' => $occurrence,
                'total_occurrences' => $totalOccurrences
            ], 400);
        }

        // BUG-001 FIX: Track actual replacements made
        $actualReplacements = 0;
        $count = 0;

        // Perform replacement
        $newCode = preg_replace_callback(
            $searchPattern,
            function($matches) use (&$count, $occurrence, $replace, $replaceAll, &$actualReplacements) {
                $count++;

                if ($replaceAll || $count === $occurrence) {
                    $actualReplacements++;
                    return $replace;
                }

                return $matches[0];
            },
            $oldCode
        );

        // Verify at least one replacement was made
        if ($actualReplacements === 0) {
            return new \WP_REST_Response([
                'error' => 'No replacements were made',
                'total_occurrences' => $totalOccurrences,
                'occurrence_requested' => $occurrence
            ], 400);
        }

        // Validate the new code
        $validation = CodeValidator::validate($newCode, $snippet['language']);
        if (!$validation['valid']) {
            return new \WP_REST_Response([
                'error' => 'Replacement would create invalid code',
                'validation_errors' => $validation['errors'],
                'validation_warnings' => $validation['warnings'] ?? []
            ], 400);
        }

        // Update snippet code (repository->update() keeps the old code as a
        // revision, so snippet_save {old,new} edits are undoable too).
        $success = $this->repository->update($id, ['code' => $newCode]);

        if (!$success) {
            return new \WP_REST_Response(['error' => 'Failed to update snippet'], 500);
        }

        // Generate preview (50 chars before and after the first replacement)
        $searchPosInNew = strpos($newCode, $replace);
        $previewStart = max(0, $searchPosInNew - 50);
        $previewLength = strlen($replace) + 100;
        $preview = substr($newCode, $previewStart, $previewLength);
        if ($previewStart > 0) {
            $preview = '...' . $preview;
        }
        if (($previewStart + $previewLength) < strlen($newCode)) {
            $preview = $preview . '...';
        }

        return new \WP_REST_Response($this->withRevisionWarning([
            'success' => true,
            'replacements' => $actualReplacements,  // FIX: Now returns actual count
            'total_occurrences' => $totalOccurrences,
            'occurrence_replaced' => $replaceAll ? 'all' : $occurrence,
            'snippet_id' => $id,
            'old_size' => strlen($oldCode),
            'new_size' => strlen($newCode),
            'preview' => $preview,
            'validation_warnings' => array_merge(
                $validation['warnings'] ?? [],
                self::hookTimingWarnings(array_merge($snippet, ['code' => $newCode]))
            )
        ]));
    }
}
