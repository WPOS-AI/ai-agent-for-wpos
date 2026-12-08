<?php
/**
 * Widget REST Endpoints (Thin API)
 *
 * Provides minimal CRUD operations for widgets. Business logic and validation
 * are handled by the backend MCP server.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;
use WPOS\Database\SnippetRepository;
use WPOS\Elementor\PageHelper;
use WPOS\Chat\Security;
use WPOS\Validation\WidgetInput;
use WPOS\Validation\WidgetValidator;
use WPOS\Security\RateLimiter;
use WPOS\Services\WidgetDiffService;
use WPOS\Services\WidgetPatchService;
use WPOS\Template\CssValidator;
use WPOS\Template\TwigValidator;
use WPOS\Template\JsValidator;

/**
 * Thin REST API for widget operations
 */
class WidgetEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    private WidgetRepository $repository;
    private RateLimiter $rateLimiter;
    private WidgetPatchService $patchService;
    private CssValidator $cssValidator;
    private TwigValidator $twigValidator;
    private JsValidator $jsValidator;

    public function __construct()
    {
        $this->repository = new WidgetRepository();
        $this->rateLimiter = new RateLimiter();

        // Initialize validators
        $this->cssValidator = new CssValidator();
        $this->twigValidator = new TwigValidator();
        $this->jsValidator = new JsValidator();

        // Initialize diff-based update services
        $diffService = new WidgetDiffService();
        $this->patchService = new WidgetPatchService(
            $this->repository,
            $diffService,
            $this->cssValidator,
            $this->twigValidator,
            $this->jsValidator
        );
    }

    /**
     * Register the REST API routes.
     * Note: This should be called during rest_api_init action.
     */
    public function register(): void
    {
        // Call registerRoutes directly since we're already inside rest_api_init
        $this->registerRoutes();
    }

    /**
     * Register all widget routes.
     */
    public function registerRoutes(): void
    {
        // Widget CRUD
        register_rest_route(self::NAMESPACE, '/widgets', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listWidgets'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createWidget'],
                'args' => $this->widgetBodyArgs(),
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Cross-cutting code search — greps widget templates (html/css/js)
        // and snippet code for a substring, returning per-file line matches
        // for the Site Tree "find in files" results list.
        register_rest_route(self::NAMESPACE, '/search/code', [
            'methods' => 'GET',
            'callback' => [$this, 'searchCode'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getWidget'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateWidget'],
                'args' => $this->widgetBodyArgs(),
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteWidget'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Pages that place this widget — the chat preview opens one after an
        // edit to the widget when the request named no page.
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/pages', [
            'methods' => 'GET',
            'callback' => [$this, 'getWidgetPages'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Widget operations
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/duplicate', [
            'methods' => 'POST',
            'callback' => [$this, 'duplicateWidget'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/toggle', [
            'methods' => 'POST',
            'callback' => [$this, 'toggleWidget'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Template updates
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/html', [
            'methods' => 'PUT',
            'callback' => [$this, 'updateWidgetHtml'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/css', [
            'methods' => 'PUT',
            'callback' => [$this, 'updateWidgetCss'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/js', [
            'methods' => 'PUT',
            'callback' => [$this, 'updateWidgetJs'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Template patch endpoints (for incremental updates)
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/html', [
            'methods' => 'PATCH',
            'callback' => [$this, 'patchWidgetHtml'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/css', [
            'methods' => 'PATCH',
            'callback' => [$this, 'patchWidgetCss'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/js', [
            'methods' => 'PATCH',
            'callback' => [$this, 'patchWidgetJs'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Search-based replacement (no line numbers needed)
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/replace', [
            'methods' => 'POST',
            'callback' => [$this, 'replaceInWidgetTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Config updates
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/controls', [
            'methods' => 'PUT',
            'callback' => [$this, 'updateWidgetControls'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/datasource', [
            'methods' => 'PUT',
            'callback' => [$this, 'updateWidgetDatasource'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Preview page
        register_rest_route(self::NAMESPACE, '/preview-page', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPreviewPage'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'setPreviewPage'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'clearPreviewPage'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Page widget operations
        register_rest_route(self::NAMESPACE, '/pages/(?P<page_id>\d+)/widgets', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getWidgetsOnPage'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'addWidgetToPage'],
                'permission_callback' => [$this, 'checkPermission'],
                'args' => [
                    'convert' => [
                        'type' => 'boolean',
                        'required' => false,
                        'description' => 'Convert a page that has WordPress-editor content or an earlier Elementor layout to Elementor (its content is carried over). Without it such a page is refused with 409.',
                    ],
                ],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'clearWidgetsFromPage'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Check if widget name exists
        register_rest_route(self::NAMESPACE, '/widgets/name-exists', [
            'methods' => 'GET',
            'callback' => [$this, 'checkNameExists'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Datasource preview
        register_rest_route(self::NAMESPACE, '/datasource/preview', [
            'methods' => 'POST',
            'callback' => [$this, 'previewDatasource'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Debug/Diagnostic endpoints
        register_rest_route(self::NAMESPACE, '/debug/page/(?P<page_id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'diagnosePage'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/debug/widget/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'diagnoseWidget'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // The same handler off the admin-scoped /debug prefix: an agent with a
        // write token creates a widget and must be able to test-render it (H14).
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/test-render', [
            'methods' => 'POST',
            'callback' => [$this, 'testWidgetRender'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/debug/widget/(?P<id>\d+)/test-render', [
            'methods' => 'POST',
            'callback' => [$this, 'testWidgetRender'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/debug/errors', [
            'methods' => 'GET',
            'callback' => [$this, 'getRecentErrors'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Comprehensive diagnostics endpoint
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/diagnostics', [
            'methods' => 'GET',
            'callback' => [$this, 'getDiagnostics'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Health dashboard endpoint
        register_rest_route(self::NAMESPACE, '/widgets/health', [
            'methods' => 'GET',
            'callback' => [$this, 'getHealthDashboard'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Widget Revisions
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/revisions', [
            'methods' => 'GET',
            'callback' => [$this, 'listWidgetRevisions'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/rollback', [
            'methods' => 'POST',
            'callback' => [$this, 'rollbackWidgetRevision'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Template Preview
        register_rest_route(self::NAMESPACE, '/widgets/preview', [
            'methods' => 'POST',
            'callback' => [$this, 'previewTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Bulk Operations
        register_rest_route(self::NAMESPACE, '/widgets/bulk-create', [
            'methods' => 'POST',
            'callback' => [$this, 'bulkCreateWidgets'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/bulk-update', [
            'methods' => 'POST',
            'callback' => [$this, 'bulkUpdateWidgets'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Test datasource configuration
        register_rest_route(self::NAMESPACE, '/datasource/test', [
            'methods' => 'POST',
            'callback' => [$this, 'testDatasource'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Draft workflow
        register_rest_route(self::NAMESPACE, '/widgets/drafts', [
            'methods' => 'POST',
            'callback' => [$this, 'createDraft'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/drafts/(?P<id>\d+)/template', [
            'methods' => 'PUT',
            'callback' => [$this, 'updateDraftTemplate'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/drafts/(?P<id>\d+)/controls/add', [
            'methods' => 'POST',
            'callback' => [$this, 'addDraftControl'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/drafts/(?P<id>\d+)/datasource', [
            'methods' => 'PUT',
            'callback' => [$this, 'setDraftDatasource'],
            'args' => $this->widgetBodyArgs(),
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/widgets/drafts/(?P<id>\d+)/activate', [
            'methods' => 'POST',
            'callback' => [$this, 'activateWidget'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Template library
        register_rest_route(self::NAMESPACE, '/templates', [
            'methods' => 'GET',
            'callback' => [$this, 'getWidgetTemplates'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Clone widget
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/clone', [
            'methods' => 'POST',
            'callback' => [$this, 'cloneWidget'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Export widget
        register_rest_route(self::NAMESPACE, '/widgets/(?P<id>\d+)/export', [
            'methods' => 'GET',
            'callback' => [$this, 'exportWidget'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Import widget
        register_rest_route(self::NAMESPACE, '/widgets/import', [
            'methods' => 'POST',
            'callback' => [$this, 'importWidget'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Widget checksums (for file-based sync)
        register_rest_route(self::NAMESPACE, '/widgets/checksums', [
            'methods' => 'GET',
            'callback' => [$this, 'getWidgetChecksums'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Bulk sync endpoint (create or update multiple widgets)
        register_rest_route(self::NAMESPACE, '/widgets/sync', [
            'methods' => 'POST',
            'callback' => [$this, 'syncWidgets'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Check if the request is authorized.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        $method = $request->get_method();

        // FEATURE-GATING: Allow GET (reading widgets) - existing widgets should work
        // CREATE/UPDATE/DELETE require license (AI-powered features)
        if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'])) {
            // SECURITY: AI widget creation/modification requires valid license
            if (!Security::hasValidLicense()) {
                return new \WP_Error(
                    'license_required_ai',
                    'Creating and modifying widgets with AI requires a valid license. Existing widgets will continue to work.',
                    ['status' => 402]
                );
            }

            // SECURITY: Verify domain lock for AI features
            $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent('domain_lock_blocked_widget_modification', [
                    'code' => $domainCheck['code'],
                    'ip' => Security::getClientIp(),
                    'method' => $method,
                ]);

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
                return self::userMayWriteCode($method);
            }
        }

        // Check for API key (MCP server requests)
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
            // No error here on purpose. A logged-in admin can also be carrying
            // a stale MCP header, and answering from inside this block would
            // refuse them before the manage_options fallback below ever runs.
            // The "no key stored at all" answer belongs at the tail.
        }

        // Check for signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        // Allow logged-in admin users even without nonce (for direct REST calls)
        if (current_user_can('manage_options')) {
            return self::userMayWriteCode($method);
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /**
     * Widgets carry Twig/HTML, CSS and JS that is printed on the site, so a
     * person changing one needs unfiltered_html, as in the admin-ajax path
     * (AjaxHandler::verifyRequest). Reads stay open to administrators.
     *
     * @return bool|\WP_Error
     */
    private static function userMayWriteCode(string $method) {
        if (!in_array($method, ['POST', 'PUT', 'PATCH'], true) || current_user_can('unfiltered_html')) {
            return true;
        }
        return new \WP_Error(
            'wpos_unfiltered_html_required',
            __('Changing widget code requires the unfiltered_html capability.', 'ai-agent-for-wpos'),
            ['status' => 403]
        );
    }

    /**
     * Strip CDATA sections from template code.
     * Claude AI sometimes wraps code in CDATA which breaks rendering.
     *
     * @param string $code Template code (HTML/CSS/JS)
     * @return string Cleaned code without CDATA
     */
    private function stripCDATA(string $code): string
    {
        if (empty($code)) {
            return $code;
        }

        // Remove standard CDATA sections: <![CDATA[ ... ]]>
        $code = preg_replace('/<!\[CDATA\[(.*?)\]\]>/s', '$1', $code);

        // Remove JavaScript-style CDATA with comments:
        // //<![CDATA[
        // code here
        // //]]>
        $code = preg_replace('/\/\/\s*<!\[CDATA\[\s*\n?(.*?)\n?\s*\/\/\s*\]\]>/s', '$1', $code);

        // Remove CSS/multiline comment style CDATA:
        // /*<![CDATA[*/
        // code here
        // /*]]>*/
        $code = preg_replace('/\/\*\s*<!\[CDATA\[\s*\*\/\s*\n?(.*?)\n?\s*\/\*\s*\]\]>\s*\*\//s', '$1', $code);

        return trim($code);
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
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ========================================
    // Widget CRUD Operations
    // ========================================

    /**
     * List all widgets.
     */
    public function listWidgets(\WP_REST_Request $request): \WP_REST_Response
    {
        // Get pagination parameters
        $page = (int) $request->get_param('page') ?: 1;
        $perPage = (int) $request->get_param('per_page') ?: 50;
        $perPage = min($perPage, 100); // Max 100 items per page

        // Get filter parameters
        $filters = [];
        if ($request->has_param('status')) {
            $filters['status'] = (bool) $request->get_param('status');
        }
        if ($request->has_param('search')) {
            $filters['search'] = sanitize_text_field($request->get_param('search'));
        }

        // Get sorting parameters
        $orderBy = $request->get_param('order_by') ?: 'updated_at';
        $order = strtoupper($request->get_param('order') ?: 'DESC');

        // Get paginated results
        $paginated = $this->repository->paginate($page, $perPage, $filters, $orderBy, $order);

        $result = [];
        foreach ($paginated['items'] as $widget) {
            $result[] = [
                'id' => $widget->getId(),
                'name' => $widget->getName(),
                'title' => $widget->getTitle(),
                'icon' => $widget->getIcon(),
                'is_active' => $widget->isActive(),
                'created_at' => $widget->getCreatedAt(),
                'updated_at' => $widget->getUpdatedAt(),
            ];
        }

        return new \WP_REST_Response([
            'widgets' => $result,
            'pagination' => $paginated['pagination'],
        ]);
    }

    /**
     * Case-insensitive substring search across widget templates and snippet
     * code. Returns one result entry per matching file (a widget's html/css/js
     * is three separate files), each carrying up to $maxPerFile matching lines
     * with 1-based line numbers — the shape the Site Tree "find in files"
     * results list renders and clicks through to open at a line.
     */
    public function searchCode(\WP_REST_Request $request): \WP_REST_Response
    {
        $q = trim((string) $request->get_param('q'));
        if (strlen($q) < 2) {
            return new \WP_REST_Response(['query' => $q, 'total' => 0, 'results' => []]);
        }

        $maxResults = 60;   // cap total result-files so a common term stays responsive
        $maxPerFile = 10;   // cap matching lines shown per file

        $results = [];

        // Widgets — html / css / js templates.
        foreach ($this->repository->getAll() as $widget) {
            $templates = $widget->getTemplates();
            foreach (['html', 'css', 'js'] as $lang) {
                $body = isset($templates[$lang]) ? (string) $templates[$lang] : '';
                if ($body === '' || stripos($body, $q) === false) {
                    continue;
                }
                $matches = $this->grepLines($body, $q, $maxPerFile);
                if (empty($matches)) {
                    continue;
                }
                $results[] = [
                    'kind' => 'widget',
                    'id' => $widget->getId(),
                    'name' => $widget->getName(),
                    'title' => $widget->getTitle() ?: $widget->getName(),
                    'lang' => $lang,
                    'matches' => $matches,
                ];
                if (count($results) >= $maxResults) {
                    break 2;
                }
            }
        }

        // Snippets — single code body per snippet.
        if (count($results) < $maxResults) {
            $snippetRepo = new SnippetRepository();
            foreach ($snippetRepo->getAll() as $snip) {
                $body = (string) ($snip['code'] ?? '');
                if ($body === '' || stripos($body, $q) === false) {
                    continue;
                }
                $matches = $this->grepLines($body, $q, $maxPerFile);
                if (empty($matches)) {
                    continue;
                }
                $label = $snip['title'] ?? ('Snippet #' . ($snip['id'] ?? ''));
                $results[] = [
                    'kind' => 'snippet',
                    'id' => (int) ($snip['id'] ?? 0),
                    'name' => $label,
                    'title' => $label,
                    'lang' => $snip['language'] ?? 'php',
                    'matches' => $matches,
                ];
                if (count($results) >= $maxResults) {
                    break;
                }
            }
        }

        $total = 0;
        foreach ($results as $r) {
            $total += count($r['matches']);
        }

        return new \WP_REST_Response([
            'query' => $q,
            'total' => $total,
            'results' => $results,
        ]);
    }

    /**
     * Collect up to $max lines from $body that contain $needle (case-
     * insensitive), each as ['line' => <1-based>, 'text' => <trimmed,
     * length-capped line>].
     */
    private function grepLines(string $body, string $needle, int $max): array
    {
        $lines = preg_split("/\r\n|\r|\n/", $body);
        if ($lines === false) {
            return [];
        }
        $out = [];
        foreach ($lines as $i => $line) {
            if (stripos($line, $needle) === false) {
                continue;
            }
            $text = trim($line);
            $text = function_exists('mb_substr') ? mb_substr($text, 0, 240) : substr($text, 0, 240);
            $out[] = ['line' => $i + 1, 'text' => $text];
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /**
     * Get a single widget.
     */
    /**
     * Front-end pages/posts that place the widget: [{id, url, title}], most
     * recently modified first. Elementor revisions/autosaves are skipped.
     */
    public function getWidgetPages(\WP_REST_Request $request): \WP_REST_Response
    {
        $widget = $this->repository->getById((int) $request->get_param('id'));
        if (!$widget) {
            return new \WP_REST_Response(['pages' => []], 404);
        }
        $usage = \WPOS\Widget\WidgetUsage::find($widget->getName(), 50);
        $pages = [];
        foreach (array_unique(array_merge($usage['elementor'], $usage['gutenberg'])) as $postId) {
            $post = get_post($postId);
            if (!$post || $post->post_type === 'revision' || $post->post_status === 'trash' || $post->post_status === 'auto-draft') {
                continue;
            }
            $url = get_permalink($post);
            if (!$url) {
                continue;
            }
            $pages[] = [
                'id' => (int) $post->ID,
                'url' => $url,
                'title' => get_the_title($post),
                'modified' => (string) $post->post_modified_gmt,
            ];
        }
        usort($pages, static fn($a, $b) => strcmp($b['modified'], $a['modified']));
        return new \WP_REST_Response(['pages' => $pages], 200);
    }

    public function getWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $widget = $this->repository->getFresh($id);

        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        $templates = $widget->getTemplates();

        // Generate line-numbered versions of templates
        $htmlLines = $this->generateLineNumberedArray($templates['html'] ?? '');
        $cssLines = $this->generateLineNumberedArray($templates['css'] ?? '');
        $jsLines = $this->generateLineNumberedArray($templates['js'] ?? '');

        return new \WP_REST_Response([
            'id' => $widget->getId(),
            'name' => $widget->getName(),
            'title' => $widget->getTitle(),
            'icon' => $widget->getIcon(),
            'is_active' => $widget->isActive(),
            'templates' => $templates,
            // Data-source credentials are not for read-scope MCP tokens (M-cred).
            'config' => \WPOS\DataSource\CredentialRedactor::forCurrentCaller($widget->getConfig()),
            'created_at' => $widget->getCreatedAt(),
            'updated_at' => $widget->getUpdatedAt(),
            // Line-numbered versions (NEW!)
            'html_lines' => $htmlLines,
            'css_lines' => $cssLines,
            'js_lines' => $jsLines,
        ]);
    }

    /**
     * Generate line-numbered array from template content
     *
     * @param string $content Template content
     * @return array Array of objects with line and content keys
     */
    private function generateLineNumberedArray(string $content): array
    {
        if (empty($content)) {
            return [];
        }

        $lines = explode("\n", $content);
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
     * `args` for the widget write routes: every body field the handlers read is
     * type-checked by WordPress before the handler runs, so a wrong JSON type is
     * a 400 naming the field rather than a 500 (an array where text is expected)
     * or a silent coercion ({"active":"false"} is a truthy string).
     */
    private function widgetBodyArgs(): array
    {
        $check = static function ($value, $request, $param) {
            $error = WidgetInput::flatError([$param => $value]);
            return $error === null
                ? true
                : new \WP_Error('rest_invalid_param', $error, ['status' => 400]);
        };

        $args = [];
        foreach (WidgetInput::FLAT_FIELDS as $field) {
            $args[$field] = ['validate_callback' => $check];
        }
        return $args;
    }

    /**
     * The template a PUT html/css/js request replaces the stored one with, or
     * null when the request carries none. An absent field used to read as '',
     * so a body that only renamed the widget answered 200 and erased its markup.
     * An explicit empty string is still a deliberate clear.
     */
    private function templateParam(\WP_REST_Request $request, string $field): ?string
    {
        $value = $request->get_param($field);
        return is_string($value) ? $value : null;
    }

    /** 400 for a PUT html/css/js request without the template it replaces. */
    private function missingTemplate(string $field): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'success' => false,
            'error' => "Missing {$field}: send the full new template. Nothing was changed.",
            'error_type' => 'missing_param',
        ], 400);
    }

    /** 400 for a request body whose shape the handler cannot use. */
    private function invalidBody(string $message): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'error' => $message,
            'error_type' => 'invalid_param',
        ], 400);
    }

    /**
     * Create a new widget.
     */
    public function createWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit
        $rateCheck = $this->rateLimiter->checkLimit('create');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget creations. Please try again later.',
                'limit' => $rateCheck['limit'],
                'reset' => $rateCheck['reset'],
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
                'X-RateLimit-Limit' => $rateCheck['limit'],
                'X-RateLimit-Remaining' => $rateCheck['remaining'],
                'X-RateLimit-Reset' => $rateCheck['reset'],
            ]);
        }

        $body = $request->get_json_params();

        // Required fields
        if (empty($body['name']) || empty($body['title'])) {
            return new \WP_REST_Response([
                'error' => 'Name and title are required',
            ], 400);
        }

        // Validate widget schema BEFORE creation
        $validator = new WidgetValidator();
        $validation = $validator->validateWidget([
            'name' => $body['name'],
            'title' => $body['title'],
            'html_template' => $this->stripCDATA($body['html_template'] ?? ''),
            'css_template' => $this->stripCDATA($body['css_template'] ?? ''),
            'js_template' => $this->stripCDATA($body['js_template'] ?? ''),
            'controls' => $body['controls'] ?? [],
            'data_source' => $body['data_source'] ?? null,
        ]);

        // If validation fails, return errors
        if (!$validation['valid']) {
            // Get first error for top-level message
            $firstError = !empty($validation['errors'])
                ? $validation['errors'][0]
                : ['message' => 'Widget validation failed'];

            $errorMessage = isset($firstError['line'])
                ? sprintf('%s (line %d)', $firstError['message'], $firstError['line'])
                : $firstError['message'];

            return new \WP_REST_Response([
                'success' => false,
                'error' => $errorMessage,
                'error_type' => $firstError['type'] ?? 'validation_error',
                'validation' => $validation,
            ], 400);
        }

        // Check if name exists
        if ($this->repository->nameExists($body['name'])) {
            return new \WP_REST_Response([
                'error' => "Widget with name '{$body['name']}' already exists",
            ], 409);
        }

        $data = [
            'name' => sanitize_key($body['name']),
            'title' => sanitize_text_field($body['title']),
            'icon' => sanitize_key($body['icon'] ?? 'eicon-code'),
            'templates' => [
                'html' => $this->stripCDATA($body['html_template'] ?? ''),
                'css' => $this->stripCDATA($body['css_template'] ?? ''),
                'js' => $this->stripCDATA($body['js_template'] ?? ''),
            ],
            'config' => [
                'controls' => $body['controls'] ?? [],
                'data_source' => $body['data_source'] ?? null,
                'options' => [],
            ],
            'is_active' => 1,
        ];

        // Link to theme if specified
        if (isset($body['theme_id'])) {
            $data['theme_id'] = (int) $body['theme_id'];
        }

        $widgetId = $this->repository->create($data);

        if ($widgetId === false) {
            return new \WP_REST_Response([
                'error' => 'Failed to create widget',
            ], 500);
        }

        $result = [
            'success' => true,
            'widget_id' => $widgetId,
            'name' => $data['name'],
        ];

        // Auto-add to preview page if configured
        $previewPageId = PageHelper::getPreviewPageId();
        if ($previewPageId) {
            $this->registerCreatedWidgetWithElementor($data['name']);
            // Through the engine as the user engineUserId() names (an X-MCP-API-Key call has no
            // current user; Elementor saves only for a user who may edit the page), in that user's
            // draft when the preview page is published or private (spec 03 §4.4 rule 3).
            $added = PageHelper::asUser(
                $this->engineUserId($request, (int) $previewPageId),
                static fn () => PageHelper::addWidget((int) $previewPageId, $data['name'])
            );
            if (!is_wp_error($added)) {
                $inDraft = ($added['source'] ?? null) === 'draft';
                $result['added_to_page'] = $previewPageId;
                // The live permalink does not show a widget added in a draft; the Elementor editor
                // link (the engine's edit_url) opens that draft.
                $result['page_url'] = $inDraft && !empty($added['edit_url'])
                    ? (string) $added['edit_url']
                    : get_permalink($previewPageId);
                $result['page_in_draft'] = $inDraft;
                if ($inDraft) {
                    // page_url is the editor link here, not the live page: say so, so an agent
                    // never tells the person the widget is already live (review of #659).
                    $result['page_notice'] = sprintf(
                        'The widget was added to your Elementor draft of page %d, not the live page: page_url opens that draft in the Elementor editor. It goes live when the draft is published (el_publish post_id %d).',
                        (int) $previewPageId,
                        (int) $previewPageId
                    );
                }
                $result['page_source'] = $added['source'] ?? null;
                if (!empty($added['edit_url'])) {
                    $result['page_edit_url'] = (string) $added['edit_url'];
                }
            } else {
                // The widget is created either way; say why it is not on the preview page.
                $result['add_to_page_error'] = [
                    'code' => $added->get_error_code(),
                    'message' => $added->get_error_message(),
                ];
            }
        }

        return new \WP_REST_Response($result, 201);
    }

    /**
     * Register a widget created in this request with Elementor, so the
     * engine's add (which refuses a type Elementor has not registered,
     * el_unknown_type) can place it on the preview page now. Elementor
     * registers the WPOS widgets once per request, on its widgets-manager
     * init, which may already have run; the wpos_widget_updated listener
     * (Core\Plugin) has already dropped the registry's memo of the widget
     * table, so registerAll() sees the new row. Widgets_Manager::register()
     * replaces a type of the same name (includes/managers/widgets.php,
     * Elementor 3.5-4.3.5).
     */
    private function registerCreatedWidgetWithElementor(string $name): void
    {
        if (!PageHelper::isElementorActive() || !isset(\Elementor\Plugin::$instance->widgets_manager)) {
            return;
        }
        if (PageHelper::isRegisteredWidgetType(PageHelper::normalizeWidgetName($name))) {
            return;
        }
        try {
            $registry = \WPOS\Core\Plugin::instance()->get(\WPOS\Widget\WidgetRegistry::class);
            if ($registry instanceof \WPOS\Widget\WidgetRegistry) {
                $registry->registerAll(\Elementor\Plugin::$instance->widgets_manager);
            }
        } catch (\Throwable $e) {
            // The add then answers el_unknown_type, reported as add_to_page_error.
            \error_log('WPOS: could not register the new widget with Elementor: ' . $e->getMessage());
        }
    }

    /**
     * Update a widget.
     */
    public function updateWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
                'limit' => $rateCheck['limit'],
                'reset' => $rateCheck['reset'],
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
                'X-RateLimit-Limit' => $rateCheck['limit'],
                'X-RateLimit-Remaining' => $rateCheck['remaining'],
                'X-RateLimit-Reset' => $rateCheck['reset'],
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        $data = [];
        if (isset($body['title'])) {
            $data['title'] = sanitize_text_field($body['title']);
        }
        if (isset($body['icon'])) {
            $data['icon'] = sanitize_key($body['icon']);
        }
        if (isset($body['is_active'])) {
            $isActive = WidgetInput::bool($body['is_active']);
            if ($isActive === null) {
                return $this->invalidBody('is_active must be a boolean');
            }
            $data['is_active'] = $isActive ? 1 : 0;
        }
        if (array_key_exists('theme_id', $body)) {
            $data['theme_id'] = $body['theme_id'] !== null ? (int) $body['theme_id'] : null;
        }

        if (empty($data)) {
            return new \WP_REST_Response([
                'success' => true,
                'message' => 'No changes provided',
            ]);
        }

        $result = $this->repository->update($id, $data);

        return new \WP_REST_Response([
            'success' => $result,
            'message' => $result ? 'Widget updated' : 'Failed to update widget',
        ]);
    }

    /**
     * Delete a widget.
     */
    public function deleteWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        $title = $widget->getTitle();
        $result = $this->repository->delete($id);

        return new \WP_REST_Response([
            'success' => $result,
            'message' => $result ? "Widget '{$title}' deleted" : 'Failed to delete widget',
        ]);
    }

    /**
     * Duplicate a widget.
     */
    public function duplicateWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $newId = $this->repository->duplicate($id);

        if ($newId === false) {
            return new \WP_REST_Response([
                'error' => 'Failed to duplicate widget',
                'widget_id' => $id,
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'new_widget_id' => $newId,
        ], 201);
    }

    /**
     * Toggle widget active status.
     */
    public function toggleWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        // {"active":"false"} is the STRING "false", which PHP calls true.
        $active = WidgetInput::bool($body['active'] ?? true);
        if ($active === null) {
            return $this->invalidBody('active must be a boolean');
        }
        $result = $this->repository->toggleActive($id, $active);

        return new \WP_REST_Response([
            'success' => $result,
            'active' => $active,
            'message' => $result
                ? ($active ? 'Widget activated' : 'Widget deactivated')
                : 'Failed to toggle widget',
        ]);
    }

    // ========================================
    // Template Updates
    // ========================================

    /**
     * Update widget HTML template with diff tracking.
     */
    public function updateWidgetHtml(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $template = $this->templateParam($request, 'html_template');
        if ($template === null) {
            return $this->missingTemplate('html_template');
        }

        try {
            $newHtml = $this->stripCDATA($template);
            $result = $this->patchService->updateHtmlWithDiff($id, $newHtml);

            // Log diff information
            \error_log(sprintf(
                '[WPOS] HTML diff for widget #%d - %s (additions: %d, deletions: %d, changed: %d/%d lines, %.2f%%)',
                $id,
                $result['summary'],
                $result['stats']['additions'] ?? 0,
                $result['stats']['deletions'] ?? 0,
                $result['stats']['changed_lines'] ?? 0,
                $result['stats']['total_lines'] ?? 0,
                $result['stats']['change_percentage'] ?? 0
            ));

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'HTML template updated',
                'diff' => $result['diff'],
                'stats' => $result['stats'],
                'summary' => $result['summary'],
                'has_changes' => $result['has_changes'],
                'diff_display' => $result['has_changes']
                    ? "📝 " . $result['summary'] . "\n\n" . $result['diff']
                    : "No changes detected",
            ]);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'widget_id' => $id,
            ], 400);
        }
    }

    /**
     * Update widget CSS template with diff tracking.
     */
    public function updateWidgetCss(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $template = $this->templateParam($request, 'css_template');
        if ($template === null) {
            return $this->missingTemplate('css_template');
        }

        try {
            $newCss = $this->stripCDATA($template);
            $result = $this->patchService->updateCssWithDiff($id, $newCss);

            // Log diff information
            \error_log(sprintf(
                '[WPOS] CSS diff for widget #%d - %s (additions: %d, deletions: %d, changed: %d/%d lines, %.2f%%)',
                $id,
                $result['summary'],
                $result['stats']['additions'] ?? 0,
                $result['stats']['deletions'] ?? 0,
                $result['stats']['changed_lines'] ?? 0,
                $result['stats']['total_lines'] ?? 0,
                $result['stats']['change_percentage'] ?? 0
            ));

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'CSS template updated',
                'diff' => $result['diff'],
                'stats' => $result['stats'],
                'summary' => $result['summary'],
                'has_changes' => $result['has_changes'],
                'diff_display' => $result['has_changes']
                    ? "🎨 " . $result['summary'] . "\n\n" . $result['diff']
                    : "No changes detected",
            ]);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'widget_id' => $id,
            ], 400);
        }
    }

    /**
     * Update widget JS template with diff tracking.
     */
    public function updateWidgetJs(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $template = $this->templateParam($request, 'js_template');
        if ($template === null) {
            return $this->missingTemplate('js_template');
        }

        try {
            $newJs = $this->stripCDATA($template);
            $result = $this->patchService->updateJsWithDiff($id, $newJs);

            // Log diff information
            \error_log(sprintf(
                '[WPOS] JS diff for widget #%d - %s (additions: %d, deletions: %d, changed: %d/%d lines, %.2f%%)',
                $id,
                $result['summary'],
                $result['stats']['additions'] ?? 0,
                $result['stats']['deletions'] ?? 0,
                $result['stats']['changed_lines'] ?? 0,
                $result['stats']['total_lines'] ?? 0,
                $result['stats']['change_percentage'] ?? 0
            ));

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'JavaScript updated',
                'diff' => $result['diff'],
                'stats' => $result['stats'],
                'summary' => $result['summary'],
                'has_changes' => $result['has_changes'],
                'diff_display' => $result['has_changes']
                    ? "⚡ " . $result['summary'] . "\n\n" . $result['diff']
                    : "No changes detected",
            ]);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'widget_id' => $id,
            ], 400);
        }
    }

    // ========================================
    // Template Patch Operations
    // ========================================

    /**
     * Apply HTML patch to widget template.
     */
    public function patchWidgetHtml(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        try {
            $patch = $body['patch'] ?? '';
            if (empty($patch)) {
                throw new \Exception('Patch content is required');
            }

            $result = $this->patchService->applyHtmlPatch($id, $patch);

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'HTML patch applied',
                'old_size' => $result['old_size'],
                'new_size' => $result['new_size'],
                'patch_size' => $result['patch_size'],
                'compression_ratio' => round($result['compression_ratio'] * 100, 2) . '%',
            ]);
        } catch (\Exception $e) {
            return $this->patchErrorResponse($id, 'html', $e);
        }
    }

    /**
     * Error payload for a failed patch.
     *
     * A unified diff only applies against the exact content it was generated
     * from, so a context/removal mismatch almost always means the widget moved
     * on since the caller last read it. Returning the message alone cost a
     * round trip at best — and at worst the caller re-sent the same stale patch
     * because it had nothing new to work from. Ship the current template with
     * the error so the diff can be regenerated immediately.
     */
    private function patchErrorResponse(int $id, string $templateType, \Exception $e): \WP_REST_Response
    {
        $message = $e->getMessage();
        $payload = [
            'success' => false,
            'error' => $message,
            'widget_id' => $id,
        ];

        // Only the "your patch no longer fits" family — a missing widget or a
        // failed validator gains nothing from a content dump.
        $isStale = stripos($message, 'context mismatch') !== false
            || stripos($message, 'removal mismatch') !== false
            || stripos($message, 'beyond end of file') !== false
            || stripos($message, 'but file only has') !== false;

        if ($isStale) {
            $widget = $this->repository->getById($id);
            if ($widget) {
                $templates = $widget->getTemplates();
                $current = (string) ($templates[$templateType] ?? '');
                $payload['template_type'] = $templateType;
                $payload['current_content'] = $current;
                $payload['current_line_count'] = $current === '' ? 0 : substr_count($current, "\n") + 1;
                $payload['hint'] = 'The patch was generated against an older version of this template. '
                    . 'Regenerate the diff against current_content above and retry. '
                    . 'Do not resend the same patch — it will fail again. '
                    . 'To replace exact text without building a diff, use the widget replace endpoint instead.';
            }
        }

        return new \WP_REST_Response($payload, 400);
    }

    /**
     * Apply CSS patch to widget template.
     */
    public function patchWidgetCss(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        try {
            $patch = $body['patch'] ?? '';
            if (empty($patch)) {
                throw new \Exception('Patch content is required');
            }

            $result = $this->patchService->applyCssPatch($id, $patch);

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'CSS patch applied',
                'old_size' => $result['old_size'],
                'new_size' => $result['new_size'],
                'patch_size' => $result['patch_size'],
                'compression_ratio' => round($result['compression_ratio'] * 100, 2) . '%',
            ]);
        } catch (\Exception $e) {
            return $this->patchErrorResponse($id, 'css', $e);
        }
    }

    /**
     * Apply JavaScript patch to widget template.
     */
    public function patchWidgetJs(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        try {
            $patch = $body['patch'] ?? '';
            if (empty($patch)) {
                throw new \Exception('Patch content is required');
            }

            $result = $this->patchService->applyJsPatch($id, $patch);

            return new \WP_REST_Response([
                'success' => true,
                'message' => 'JavaScript patch applied',
                'old_size' => $result['old_size'],
                'new_size' => $result['new_size'],
                'patch_size' => $result['patch_size'],
                'compression_ratio' => round($result['compression_ratio'] * 100, 2) . '%',
            ]);
        } catch (\Exception $e) {
            return $this->patchErrorResponse($id, 'js', $e);
        }
    }

    /**
     * Replace text in widget template (search-based, no line numbers needed).
     */
    public function replaceInWidgetTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        try {
            // Validate parameters
            $templateType = $body['template_type'] ?? '';
            $search = $body['search'] ?? '';
            $replace = $body['replace'] ?? '';
            $context = $body['context'] ?? null;
            $occurrence = (int)($body['occurrence'] ?? 1);
            // Batch rewrites (swapping a run of image URLs, say) want a miss to
            // be a no-op rather than an abort halfway through the set.
            $allowMissing = !empty($body['allow_missing']);

            if (!in_array($templateType, ['html', 'css', 'js'])) {
                throw new \Exception('Invalid template_type. Must be: html, css, or js');
            }

            if (empty($search)) {
                throw new \Exception('Search text is required');
            }

            if ($occurrence < 1) {
                throw new \Exception('Occurrence must be >= 1');
            }

            // Get widget
            $widget = $this->repository->getById($id);
            if (!$widget) {
                throw new \Exception("Widget not found: {$id}");
            }

            $templates = $widget->getTemplates();
            $templateKey = $templateType === 'html' ? 'html' : ($templateType === 'css' ? 'css' : 'js');
            $oldContent = $templates[$templateKey] ?? '';

            // If context provided, verify search appears near context
            if ($context !== null && !empty($context)) {
                $contextPos = strpos($oldContent, $context);
                if ($contextPos === false) {
                    throw new \Exception("Context text not found in template: {$context}");
                }

                // Check if search appears within 500 characters of context
                $searchPos = strpos($oldContent, $search);
                if ($searchPos === false) {
                    throw new \Exception("Search text not found in template: {$search}");
                }

                $distance = abs($searchPos - $contextPos);
                if ($distance > 500) {
                    throw new \Exception("Search text found but too far from context (>{$distance} chars away). Context may not be unique enough.");
                }
            }

            // Perform replacement
            $count = 0;
            $newContent = preg_replace_callback(
                '/' . preg_quote($search, '/') . '/',
                function($matches) use (&$count, $occurrence, $replace) {
                    $count++;
                    return ($count === $occurrence) ? $replace : $matches[0];
                },
                $oldContent,
                -1,
                $replacements
            );

            if ($replacements === 0) {
                if ($allowMissing) {
                    return new \WP_REST_Response([
                        'success' => true,
                        'replacements' => 0,
                        'skipped' => true,
                        'template_type' => $templateType,
                        'message' => 'Search text not present; template left unchanged (allow_missing was set).',
                    ]);
                }
                throw new \Exception("Search text not found: {$search}");
            }

            // Validate the result based on template type
            if ($templateType === 'css') {
                $validation = $this->cssValidator->validateScoping($newContent);
                if (!$validation['valid']) {
                    throw new \Exception('Replacement resulted in invalid CSS: ' . ($validation['error'] ?? 'Invalid CSS'));
                }
            } elseif ($templateType === 'js') {
                $validation = $this->jsValidator->validate($newContent);
                if (!$validation['valid']) {
                    throw new \Exception('Replacement resulted in invalid JavaScript: ' . ($validation['error'] ?? 'Invalid JavaScript'));
                }
            } elseif ($templateType === 'html') {
                $validation = $this->twigValidator->validate($newContent);
                if (!$validation['valid']) {
                    throw new \Exception('Replacement resulted in invalid HTML/Twig: ' . ($validation['error'] ?? 'Invalid HTML'));
                }
            }

            // Update template
            $templates[$templateKey] = $newContent;
            $success = $this->repository->update($id, ['templates' => $templates]);

            if (!$success) {
                throw new \Exception('Failed to update widget template');
            }

            // Generate preview (show context around the change)
            $replacePos = strpos($newContent, $replace);
            $previewStart = max(0, ($replacePos !== false ? $replacePos : 0) - 50);
            $previewLength = strlen($replace) + 100;
            $preview = substr($newContent, $previewStart, $previewLength);
            if ($previewStart > 0) {
                $preview = '...' . $preview;
            }
            if ($previewStart + $previewLength < strlen($newContent)) {
                $preview = $preview . '...';
            }

            return new \WP_REST_Response([
                'success' => true,
                'replacements' => $replacements,
                'template_type' => $templateType,
                'old_size' => strlen($oldContent),
                'new_size' => strlen($newContent),
                'preview' => $preview,
            ]);
        } catch (\Exception $e) {
            $payload = [
                'success' => false,
                'error' => $e->getMessage(),
                'widget_id' => $id,
            ];

            // A missed search is nearly always a stale copy of the template, and
            // the message alone gave the caller nothing to correct with — it
            // would retry the same string or start guessing. Say where the
            // search stopped matching and show that part of the live template.
            if (str_contains($e->getMessage(), 'Search text not found')
                && isset($oldContent, $search)
                && is_string($oldContent) && is_string($search)
            ) {
                $payload['template_type'] = $templateType ?? null;
                $payload = array_merge($payload, $this->searchMissDetails($oldContent, $search));
                $payload['hint'] = 'The template no longer contains that exact text. '
                    . 'Read the widget again and rebuild the search string from the current content. '
                    . 'Pass allow_missing: true if a miss should be a no-op instead of an error.';
            }

            return new \WP_REST_Response($payload, 400);
        }
    }

    /**
     * Explain why an exact search missed.
     *
     * Returns the two cheap answers first (it differs only in case, or only in
     * whitespace — between them the majority of misses), then binary-searches
     * for the longest prefix of the search that IS present. That prefix is the
     * exact point where the caller's copy and the live template diverge, and
     * the surrounding lines are what they need to rewrite the search string.
     *
     * @return array Extra fields to merge into the error payload.
     */
    private function searchMissDetails(string $haystack, string $needle): array
    {
        $details = [];

        if ($needle !== '' && stripos($haystack, $needle) !== false) {
            $details['case_insensitive_match'] = true;
        }
        $squash = static function (string $s): string {
            return trim((string) preg_replace('/\s+/', ' ', $s));
        };
        if ($needle !== '' && strpos($squash($haystack), $squash($needle)) !== false) {
            $details['whitespace_insensitive_match'] = true;
        }

        // Longest prefix of $needle that still occurs in $haystack.
        $lo = 0;
        $hi = strlen($needle);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if (strpos($haystack, substr($needle, 0, $mid)) !== false) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        $details['matched_prefix_length'] = $lo;

        if ($lo > 0) {
            $matched = substr($needle, 0, $lo);
            $details['matched_prefix'] = $matched;
            $details['diverges_at_offset'] = $lo;

            $pos = strpos($haystack, $matched);
            if ($pos !== false) {
                $lines = preg_split('/\r\n|\r|\n/', $haystack) ?: [];
                $lineNo = substr_count(substr($haystack, 0, $pos), "\n"); // 0-based
                $from = max(0, $lineNo - 2);
                $nearby = [];
                foreach (array_slice($lines, $from, 5, true) as $i => $text) {
                    $nearby[] = ['line' => $i + 1, 'text' => $text];
                }
                $details['nearby_lines'] = $nearby;
            }
        }

        return $details;
    }

    // ========================================
    // Config Updates
    // ========================================

    /**
     * Update widget controls.
     */
    public function updateWidgetControls(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $widget = $this->repository->getFresh($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        $config = $widget->getConfig();
        $config['controls'] = $body['controls'] ?? [];

        $result = $this->repository->update($id, ['config' => $config]);

        return new \WP_REST_Response([
            'success' => $result,
            'message' => $result ? 'Controls updated' : 'Failed to update controls',
        ]);
    }

    /**
     * Update widget data source.
     */
    public function updateWidgetDatasource(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit (uses update limit)
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429, [
                'Retry-After' => $rateCheck['reset'] - time(),
            ]);
        }

        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $widget = $this->repository->getFresh($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        if (empty($body['type'])) {
            return new \WP_REST_Response([
                'error' => 'Data source type is required',
            ], 400);
        }

        $config = $widget->getConfig();
        $config['data_source'] = [
            'type' => $body['type'],
            'config' => $body['config'] ?? [],
        ];

        $result = $this->repository->update($id, ['config' => $config]);

        return new \WP_REST_Response([
            'success' => $result,
            'message' => $result ? "Data source '{$body['type']}' configured" : 'Failed to update data source',
        ]);
    }

    /**
     * Preview datasource data without creating widget.
     */
    public function previewDatasource(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $type = $body['type'] ?? '';
        $config = $body['config'] ?? [];
        $limit = min((int) ($body['limit'] ?? 3), 10); // Max 10 items

        if (empty($type)) {
            return new \WP_REST_Response([
                'error' => 'Datasource type is required',
            ], 400);
        }

        $registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);
        $source = $registry->get($type);

        if (!$source) {
            return new \WP_REST_Response([
                'error' => "Unknown datasource type: {$type}",
                'available_types' => $registry->getTypes(),
            ], 400);
        }

        $startTime = microtime(true);

        try {
            // Apply limit to config
            $limitedConfig = $config;
            if ($type === 'posts') {
                $limitedConfig['posts_per_page'] = $limit;
            } elseif ($type === 'terms' || $type === 'users') {
                $limitedConfig['number'] = $limit;
            }

            $items = $source->fetch([], $limitedConfig);
            $executionTime = round((microtime(true) - $startTime) * 1000, 2);

            return new \WP_REST_Response([
                'success' => true,
                'type' => $type,
                'items' => $items,
                'items_count' => count($items),
                'sample_structure' => $this->extractItemStructure($items[0] ?? []),
                'execution_time_ms' => $executionTime,
                'config_used' => $limitedConfig,
            ]);
        } catch (\Throwable $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'type' => $type,
                'config_attempted' => $config,
            ], 400);
        }
    }

    // ========================================
    // Preview Page Operations
    // ========================================

    /**
     * Get preview page configuration.
     */
    public function getPreviewPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = PageHelper::getPreviewPageId();

        if (!$pageId) {
            return new \WP_REST_Response([
                'configured' => false,
                'message' => 'No preview page configured',
            ]);
        }

        $post = get_post($pageId);
        if (!$post) {
            return new \WP_REST_Response([
                'configured' => false,
                'message' => 'Configured preview page no longer exists',
                'stale_page_id' => $pageId,
            ]);
        }

        return new \WP_REST_Response([
            'configured' => true,
            'page_id' => $pageId,
            'page_title' => $post->post_title,
            'page_url' => get_permalink($pageId),
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
        ]);
    }

    /**
     * Set preview page.
     */
    public function setPreviewPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $pageId = (int) ($body['page_id'] ?? 0);

        if (!$pageId) {
            return new \WP_REST_Response([
                'error' => 'page_id is required',
            ], 400);
        }

        $post = get_post($pageId);
        if (!$post) {
            return new \WP_REST_Response([
                'error' => 'Page not found',
                'page_id' => $pageId,
            ], 404);
        }

        // setPreviewPageId() puts the page into Elementor builder mode, keeping
        // any existing Elementor data (never replacing it with []).
        $result = PageHelper::setPreviewPageId($pageId);

        if (!$result) {
            return new \WP_REST_Response([
                'error' => 'Failed to set preview page',
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'page_id' => $pageId,
            'page_title' => $post->post_title,
            'page_url' => get_permalink($pageId),
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
        ]);
    }

    /**
     * Clear preview page.
     */
    public function clearPreviewPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $current = PageHelper::getPreviewPageId();
        PageHelper::clearPreviewPageId();

        return new \WP_REST_Response([
            'success' => true,
            'cleared_page_id' => $current,
            'message' => $current
                ? "Preview page #{$current} cleared"
                : 'Preview page was already cleared',
        ]);
    }

    // ========================================
    // Page Widget Operations
    // ========================================

    /**
     * Add widget to page.
     */
    /**
     * List EWB widgets currently assigned to a page.
     *
     * Walks every storage path a WPOS widget can land in:
     *   • Elementor `_elementor_data` — `widgetType: ewb_<name>`
     *   • Gutenberg `post_content`     — `<!-- wp:wpos/<name> -->` blocks (and their pre-rename names)
     *
     * Widgets are returned in their on-page order (Elementor stores order
     * in the meta array; Gutenberg in parse_blocks() traversal order). The
     * union is emitted in the order encountered, so Elementor-first then
     * Gutenberg-second — matching how the front end stacks them when both
     * builders are present (rare, but supported). Each entry carries the
     * registry id/name/title plus a per-occurrence handle (Elementor
     * element_id or a synthetic `block:<n>` for Gutenberg) the SiteTree
     * can use to scroll-to / open-editor.
     */
    public function getWidgetsOnPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('page_id');

        $post = get_post($pageId);
        if (!$post) {
            return new \WP_REST_Response([
                'error' => 'Page not found',
                'page_id' => $pageId,
            ], 404);
        }

        $widgets = [];

        // 1) Elementor — `_elementor_data` meta carrying widgetType=ewb_*
        $elementorData = get_post_meta($pageId, '_elementor_data', true);
        if (!empty($elementorData)) {
            $elements = json_decode($elementorData, true);
            if (is_array($elements)) {
                $rawElementor = $this->findEwbWidgetsInElementorData($elements);
                foreach ($rawElementor as $row) {
                    $widgets[] = $this->normalizeWidgetRow(
                        $row['widget_name'] ?? '',
                        $row['widget_id'] ?? null,
                        $row['elementor_id'] ?? null,
                        (bool) ($row['widget_exists'] ?? false),
                        'elementor'
                    );
                }
            }
        }

        // 2) Gutenberg — `post_content` blocks in the wpos/* namespace or the pre-rename one (BlockNames::slugOf).
        // Walks the parsed block tree (including inner blocks / reusable
        // blocks) so nested widgets aren't missed.
        if (!empty($post->post_content) && function_exists('parse_blocks') && has_blocks($post->post_content)) {
            $blocks = parse_blocks($post->post_content);
            $slugCounts = [];
            $this->collectGutenbergEwbBlocks($blocks, $widgets, $slugCounts);
        }

        return new \WP_REST_Response([
            'page_id' => $pageId,
            'widgets' => $widgets,
        ]);
    }

    /**
     * Build the wire-shape row for a single widget occurrence on a page.
     * Looks up the registry title; falls back to the slug.
     */
    private function normalizeWidgetRow(
        string $name,
        $widgetId,
        ?string $handle,
        bool $exists,
        string $source
    ): array {
        $title = $name;
        if ($widgetId) {
            $def = $this->repository->getById((int) $widgetId);
            if ($def) {
                $title = $def->getTitle() ?: $name;
                $exists = true;
            }
        }
        return [
            'id' => $widgetId,
            'name' => $name,
            'title' => $title,
            'element_id' => $handle,
            'exists' => $exists,
            'source' => $source,
        ];
    }

    /**
     * Recursively walk parsed Gutenberg blocks and push any
     * `wpos/<slug>` (or pre-rename namespace) occurrence onto $widgets (in document order).
     *
     * Each occurrence gets a handle `gb:<slug>:<n>` where `n` is the
     * zero-based index of that slug on the page (a second Hero on the
     * same page becomes `gb:ks-hero:1`). The rendered DOM wraps each
     * widget in `<div class="ewb-widget-<slug>">`, so the React layer
     * resolves the handle to `document.querySelectorAll('.ewb-widget-<slug>')[n]`
     * for click→highlight scroll.
     *
     * $slugCounts is shared across the recursive walk so inner-block
     * occurrences continue the same per-slug counter.
     */
    private function collectGutenbergEwbBlocks(array $blocks, array &$widgets, array &$slugCounts = []): void
    {
        foreach ($blocks as $block) {
            $blockName = $block['blockName'] ?? null;
            $slug = is_string($blockName) ? \WPOS\Gutenberg\BlockNames::slugOf($blockName) : null;
            if ($slug !== null) {
                $attrs = $block['attrs'] ?? [];
                $widgetId = isset($attrs['_ewbWidgetId']) ? (int) $attrs['_ewbWidgetId'] : null;
                if (!$widgetId) {
                    // Gutenberg block slugs are dash-cased (wpos/eid-animated-card)
                    // but registry names are stored snake_cased (eid_animated_card) — the
                    // same mapping GutenbergRegistry applies when rendering (str_replace
                    // '-' => '_'). Try the raw slug first, then the underscore variant, so
                    // registered widgets resolve to their id instead of reading as orphans.
                    $def = $this->repository->findByName($slug);
                    if (!$def && strpos($slug, '-') !== false) {
                        $def = $this->repository->findByName(str_replace('-', '_', $slug));
                    }
                    if ($def) {
                        $widgetId = $def->getId();
                    }
                }
                $instance = $slugCounts[$slug] ?? 0;
                $slugCounts[$slug] = $instance + 1;
                $widgets[] = $this->normalizeWidgetRow(
                    $slug,
                    $widgetId,
                    'gb:' . $slug . ':' . $instance,
                    $widgetId !== null,
                    'gutenberg'
                );
            }
            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $this->collectGutenbergEwbBlocks($block['innerBlocks'], $widgets, $slugCounts);
            }
        }
    }

    public function addWidgetToPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('page_id');
        $body = $request->get_json_params();

        // Can specify either widget_id or widget_name
        $widgetId = $body['widget_id'] ?? null;
        $widgetName = $body['widget_name'] ?? null;

        if (!$widgetId && !$widgetName) {
            return new \WP_REST_Response([
                'error' => 'widget_id or widget_name is required',
            ], 400);
        }

        // Get widget
        if ($widgetId) {
            $widget = $this->repository->getById($widgetId);
        } else {
            $widget = $this->repository->findByName($widgetName);
        }

        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
            ], 404);
        }

        $post = get_post($pageId);
        if (!$post) {
            return new \WP_REST_Response([
                'error' => 'Page not found',
                'page_id' => $pageId,
            ], 404);
        }

        $convert = rest_sanitize_boolean($body['convert'] ?? $request->get_param('convert') ?? false);
        // Through the engine (PageHelper::addWidget, el_apply add): saved by its writer through
        // Document::save(), in the acting user's draft for a published or private page.
        $result = PageHelper::asUser(
            $this->engineUserId($request, $pageId),
            static fn () => PageHelper::addWidget($pageId, $widget->getName(), [], $convert)
        );

        if (is_wp_error($result)) {
            return self::pageErrorResponse($result, $pageId);
        }

        return new \WP_REST_Response(array_merge([
            'success' => true,
            'widget_id' => $widget->getId(),
            'widget_name' => $widget->getName(),
            'page_id' => $pageId,
            'page_url' => get_permalink($pageId),
            'container_id' => (string) ($result['refs'][PageHelper::REF_CONTAINER] ?? ''),
            'element_id' => (string) ($result['refs'][PageHelper::REF_ELEMENT] ?? ''),
        ], self::engineFields($result)));
    }

    /**
     * Clear widgets from page.
     */
    public function clearWidgetsFromPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('page_id');

        $post = get_post($pageId);
        if (!$post) {
            return new \WP_REST_Response([
                'error' => 'Page not found',
                'page_id' => $pageId,
            ], 404);
        }

        // Through the engine (PageHelper::clearEwbWidgets, el_apply remove),
        // as the user engineUserId() names; a refusal (no user who may edit
        // the page, a conflict, ...) is reported, never a removal that did
        // not happen.
        $result = PageHelper::asUser(
            $this->engineUserId($request, $pageId),
            static fn () => PageHelper::clearEwbWidgets($pageId)
        );

        if (is_wp_error($result)) {
            return self::pageErrorResponse($result, $pageId);
        }

        $removed = $result['removed'];
        $out = [
            'success' => true,
            'page_id' => $pageId,
            'widgets_removed' => $removed,
            'message' => $removed
                ? "Cleared EWB widgets from '{$post->post_title}'"
                : "No EWB widgets found on '{$post->post_title}'",
            'removed_ids' => $result['ids'],
        ];
        if ($result['result'] !== null) {
            $out = array_merge($out, self::engineFields($result['result']));
        } else {
            $out['outcome'] = 'noop';
        }

        return new \WP_REST_Response($out);
    }

    /**
     * The engine's result fields the page-widget routes add to their response
     * (spec/elementor-engine/03 §5).
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function engineFields(array $result): array
    {
        return array_intersect_key($result, array_flip(['outcome', 'source', 'base_hash', 'ops', 'refs', 'undo', 'edit_url', 'warnings']));
    }

    /**
     * The WordPress user a page-widget write runs as in the engine (Elementor
     * saves only as a user who may edit the post; the draft of a published
     * page is that user's): the current user; for an X-MCP-API-Key call the
     * member it names (keyActingUser()), or, when it names none (the key's own
     * session), the site-MCP run-as administrator, as the el REST door does
     * (ElementorEngineEndpoints::permission, 01 §4.2). 0 otherwise (a header
     * that does not resolve to a user who may edit the page): the engine then
     * refuses with el_forbidden.
     */
    private function engineUserId(\WP_REST_Request $request, int $pageId): int
    {
        $current = get_current_user_id();
        if ($current > 0) {
            return $current;
        }
        $acting = $this->keyActingUser($request, $pageId);
        if ($acting !== null) {
            return (int) $acting->ID;
        }
        $apiKey = (string) $request->get_header('X-MCP-API-Key');
        $header = (string) $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
        $storedKey = $apiKey !== '' ? (string) Security::getMcpApiKey() : '';
        if ($header === '' && !empty($storedKey) && hash_equals($storedKey, $apiKey)) {
            return \WPOS\SiteMcp\RestBridge::runUserId();
        }

        return 0;
    }

    /**
     * The WordPress user an X-MCP-API-Key request acts for, when it names one
     * (X-WPCursor-Acting-User-Id) who may edit the page. Null otherwise: no key,
     * a wrong key, no header (an owner or automation session carries no user).
     */
    private function keyActingUser(\WP_REST_Request $request, int $pageId): ?\WP_User
    {
        $apiKey = (string) $request->get_header('X-MCP-API-Key');
        $header = (string) $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
        if ($apiKey === '' || $header === '' || !ctype_digit($header)) {
            return null;
        }
        $storedKey = Security::getMcpApiKey();
        if (empty($storedKey) || !hash_equals($storedKey, $apiKey)) {
            return null;
        }
        $user = get_userdata((int) $header);

        return $user instanceof \WP_User && user_can($user, 'edit_post', $pageId) ? $user : null;
    }

    /**
     * A PageHelper refusal (WP_Error with a status) as this class's {error}
     * response; an engine refusal also carries its 07 envelope (`engine_error`).
     */
    private static function pageErrorResponse(\WP_Error $error, int $pageId): \WP_REST_Response
    {
        $data = $error->get_error_data();
        $out = [
            'success' => false,
            'error' => $error->get_error_message(),
            'code' => $error->get_error_code(),
            'page_id' => $pageId,
        ];
        if (is_array($data) && isset($data['engine_error'])) {
            $out['engine_error'] = $data['engine_error'];
        }

        return new \WP_REST_Response($out, is_array($data) && isset($data['status']) ? (int) $data['status'] : 500);
    }

    /**
     * Check if widget name exists.
     */
    public function checkNameExists(\WP_REST_Request $request): \WP_REST_Response
    {
        $name = $request->get_param('name');

        if (empty($name)) {
            return new \WP_REST_Response([
                'error' => 'name parameter is required',
            ], 400);
        }

        $exists = $this->repository->nameExists($name);

        return new \WP_REST_Response([
            'name' => $name,
            'exists' => $exists,
        ]);
    }

    // ========================================
    // DEBUG/DIAGNOSTIC METHODS
    // ========================================

    /**
     * Diagnose a page for errors.
     * Checks page health, identifies problematic widgets, and returns error details.
     */
    public function diagnosePage(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('page_id');

        $post = get_post($pageId);
        if (!$post) {
            return new \WP_REST_Response([
                'error' => 'Page not found',
                'page_id' => $pageId,
            ], 404);
        }

        $diagnosis = [
            'page_id' => $pageId,
            'page_title' => $post->post_title,
            'page_status' => $post->post_status,
            'page_url' => get_permalink($pageId),
            'is_elementor' => false,
            'ewb_widgets' => [],
            'errors' => [],
            'warnings' => [],
            'recommendations' => [],
        ];

        // Check if page uses Elementor
        $elementorData = get_post_meta($pageId, '_elementor_data', true);
        if (!empty($elementorData)) {
            $diagnosis['is_elementor'] = true;

            // Parse Elementor data to find EWB widgets
            $data = is_string($elementorData) ? json_decode($elementorData, true) : $elementorData;
            if (is_array($data)) {
                $ewbWidgets = $this->findEwbWidgetsInElementorData($data);
                $diagnosis['ewb_widgets'] = $ewbWidgets;

                // Test each EWB widget for errors
                foreach ($ewbWidgets as $index => $widgetInfo) {
                    $widgetDiagnosis = $this->diagnoseWidgetInternal($widgetInfo['widget_id']);
                    if (!empty($widgetDiagnosis['errors'])) {
                        $diagnosis['errors'] = array_merge($diagnosis['errors'], array_map(function($error) use ($widgetInfo) {
                            return "[Widget: {$widgetInfo['widget_name']}] " . $error;
                        }, $widgetDiagnosis['errors']));
                    }
                    if (!empty($widgetDiagnosis['warnings'])) {
                        $diagnosis['warnings'] = array_merge($diagnosis['warnings'], array_map(function($warning) use ($widgetInfo) {
                            return "[Widget: {$widgetInfo['widget_name']}] " . $warning;
                        }, $widgetDiagnosis['warnings']));
                    }
                    $diagnosis['ewb_widgets'][$index]['diagnosis'] = $widgetDiagnosis;
                }
            }
        }

        // Try to render the page and catch any errors
        $renderTest = $this->testPageRender($pageId);
        if (!$renderTest['success']) {
            $diagnosis['errors'][] = "Page render failed: " . $renderTest['error'];
            $diagnosis['error_details'] = $renderTest;
        }

        // Add recommendations
        if (!empty($diagnosis['errors'])) {
            $diagnosis['recommendations'][] = "Review and fix the widget errors listed above";
            $diagnosis['recommendations'][] = "Consider disabling problematic widgets temporarily";
        }

        if (empty($diagnosis['ewb_widgets'])) {
            $diagnosis['recommendations'][] = "No EWB widgets found on this page - error may be from other sources";
        }

        $diagnosis['health_status'] = empty($diagnosis['errors']) ? 'healthy' : 'critical';

        return new \WP_REST_Response($diagnosis);
    }

    /**
     * Diagnose a specific widget.
     */
    public function diagnoseWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgetId = (int) $request->get_param('id');
        $diagnosis = $this->diagnoseWidgetInternal($widgetId);

        if (isset($diagnosis['error'])) {
            return new \WP_REST_Response($diagnosis, 404);
        }

        return new \WP_REST_Response($diagnosis);
    }

    /**
     * Internal widget diagnosis logic.
     */
    private function diagnoseWidgetInternal(int $widgetId): array
    {
        $widget = $this->repository->find($widgetId);

        if (!$widget) {
            return ['error' => 'Widget not found', 'widget_id' => $widgetId];
        }

        $diagnosis = [
            'widget_id' => $widgetId,
            'widget_name' => $widget->getName(),
            'widget_title' => $widget->getTitle(),
            'is_active' => $widget->isActive(),
            'errors' => [],
            'warnings' => [],
            'template_analysis' => [],
        ];

        // Analyze HTML template
        $htmlTemplate = $widget->getHtmlTemplate();
        if (!empty($htmlTemplate)) {
            $htmlAnalysis = $this->analyzeTemplate($htmlTemplate, 'html');
            $diagnosis['template_analysis']['html'] = $htmlAnalysis;
            $diagnosis['errors'] = array_merge($diagnosis['errors'], $htmlAnalysis['errors']);
            $diagnosis['warnings'] = array_merge($diagnosis['warnings'], $htmlAnalysis['warnings']);
        } else {
            $diagnosis['warnings'][] = "HTML template is empty";
        }

        // Analyze CSS template
        $cssTemplate = $widget->getCssTemplate();
        if (!empty($cssTemplate)) {
            $cssAnalysis = $this->analyzeTemplate($cssTemplate, 'css');
            $diagnosis['template_analysis']['css'] = $cssAnalysis;
            $diagnosis['errors'] = array_merge($diagnosis['errors'], $cssAnalysis['errors']);
            $diagnosis['warnings'] = array_merge($diagnosis['warnings'], $cssAnalysis['warnings']);
        }

        // Analyze JS template
        $jsTemplate = $widget->getJsTemplate();
        if (!empty($jsTemplate)) {
            $jsAnalysis = $this->analyzeTemplate($jsTemplate, 'js');
            $diagnosis['template_analysis']['js'] = $jsAnalysis;
            $diagnosis['errors'] = array_merge($diagnosis['errors'], $jsAnalysis['errors']);
            $diagnosis['warnings'] = array_merge($diagnosis['warnings'], $jsAnalysis['warnings']);
        }

        // Check controls
        $controls = $widget->getControls();
        if (!empty($controls)) {
            $controlsAnalysis = $this->analyzeControls($controls);
            $diagnosis['controls_analysis'] = $controlsAnalysis;
            $diagnosis['errors'] = array_merge($diagnosis['errors'], $controlsAnalysis['errors']);
            $diagnosis['warnings'] = array_merge($diagnosis['warnings'], $controlsAnalysis['warnings']);
        }

        // Try test render
        $renderTest = $this->testWidgetRenderInternal($widget);
        $diagnosis['render_test'] = $renderTest;

        // Check for render failures
        if (!$renderTest['success']) {
            $diagnosis['errors'][] = [
                'type' => 'render_error',
                'message' => 'Template runtime error: ' . $renderTest['error'],
                'error_type' => $renderTest['error_type'] ?? 'unknown',
                'suggestion' => 'Fix the template syntax or check variable references'
            ];
        }

        // Check has_errors field (from issue #106)
        if (isset($renderTest['has_errors']) && $renderTest['has_errors']) {
            $diagnosis['errors'][] = [
                'type' => 'runtime_error',
                'message' => 'Template runtime error: ' . ($renderTest['error'] ?? 'Unknown error'),
                'suggestion' => 'Check render_test output for details'
            ];
        }

        // Calculate health status
        $diagnosis['health_status'] = empty($diagnosis['errors']) ? 'healthy' : 'critical';

        // Additional runtime check for error comments in output
        if ($diagnosis['health_status'] === 'healthy' && isset($renderTest['output'])) {
            if (strpos($renderTest['output'], '<!-- EWB Widget Error') !== false) {
                $diagnosis['health_status'] = 'critical';
                $diagnosis['errors'][] = [
                    'type' => 'runtime_error',
                    'message' => 'Widget renders with error comment',
                    'suggestion' => 'Check render_test output for details'
                ];
            }
        }

        return $diagnosis;
    }

    /**
     * Test render a widget with sample settings.
     */
    public function testWidgetRender(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgetId = (int) $request->get_param('id');
        $body = $request->get_json_params();
        $settings = $body['settings'] ?? [];
        $fetchDatasource = $body['fetch_datasource'] ?? false;

        $widget = $this->repository->find($widgetId);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $widgetId,
            ], 404);
        }

        $result = $this->testWidgetRenderInternal($widget, $settings, $fetchDatasource);

        return new \WP_REST_Response($result);
    }

    /**
     * Internal widget render test.
     */
    private function testWidgetRenderInternal($widget, array $settings = [], bool $fetchDatasource = false): array
    {
        $result = [
            'success' => false,
            'has_errors' => false,
            'output' => null,
            'error' => null,
            'error_type' => null,
            'error_line' => null,
        ];

        $items = [];
        $datasourceInfo = null;

        // Fetch datasource if requested
        if ($fetchDatasource && $widget->hasDataSource()) {
            try {
                $dsConfig = $widget->getDataSourceConfig();
                $registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);
                $source = $registry->get($dsConfig['type'] ?? '');

                if ($source) {
                    $items = $source->fetch($settings, $dsConfig['config'] ?? []);
                    $datasourceInfo = [
                        'type' => $dsConfig['type'],
                        'items_count' => count($items),
                        'sample_item_structure' => $this->extractItemStructure($items[0] ?? []),
                    ];
                }
            } catch (\Throwable $e) {
                $datasourceInfo = [
                    'error' => $e->getMessage(),
                    'type' => $dsConfig['type'] ?? 'unknown',
                ];
            }
        }

        // Start output buffering and error handling
        \ob_start();
        $previousErrorHandler = \set_error_handler(function($errno, $errstr, $errfile, $errline) use (&$result) {
            // An @-suppressed warning is one the caller handles itself.
            if (!(\error_reporting() & $errno)) {
                return true;
            }
            $result['error'] = $errstr;
            $result['error_type'] = $this->getErrorTypeName($errno);
            $result['error_file'] = $errfile;
            $result['error_line'] = $errline;
            return true;
        });

        try {
            // Get the template renderer
            $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);

            // Merge settings with control defaults, all the way down: the controls
            // are sections of controls, and repeater rows have field defaults (H12)
            $settings = \WPOS\Widget\ControlDefaults::apply($widget->getControls(), $settings);

            // Render the widget with items
            $output = $renderer->render($widget, $settings, $items, 'test_' . uniqid());

            // Did it render? Ask the renderer. The markup an error becomes depends
            // on who is looking (a comment for a visitor, a box for an admin, and the
            // agent is an admin), so grepping the output for the comment reported
            // a broken widget as healthy (H13).
            $renderError = $renderer->getLastError();
            if ($renderError !== null) {
                $result['success'] = false;
                $result['has_errors'] = true;
                $result['error'] = $renderError['message'];
                $result['error_type'] = 'template_error';
                $result['error_in'] = $renderError['type'];
                $result['output'] = $output;
                $result['output_length'] = strlen($output);
            } else {
                $result['success'] = true;
                $result['has_errors'] = false;  // NEW field
                $result['output'] = $output;
                $result['output_length'] = strlen($output);
            }

            // Add datasource info if available
            if ($datasourceInfo) {
                $result['datasource'] = $datasourceInfo;
            }
        } catch (\Throwable $e) {
            $result['has_errors'] = true;
            $result['error'] = $e->getMessage();
            $result['error_type'] = get_class($e);
            $result['error_file'] = $e->getFile();
            $result['error_line'] = $e->getLine();
            $result['error_trace'] = array_slice($e->getTrace(), 0, 5); // First 5 stack frames
        }

        // Restore error handler
        \restore_error_handler();
        \ob_end_clean();

        return $result;
    }

    /**
     * Extract item structure from a sample item
     */
    private function extractItemStructure(array $item): array
    {
        if (empty($item)) {
            return [];
        }

        $structure = [];
        foreach ($item as $key => $value) {
            $type = gettype($value);

            if (is_array($value)) {
                if (empty($value)) {
                    $structure[$key] = 'array(empty)';
                } elseif (isset($value[0])) {
                    // Indexed array
                    $structure[$key] = 'array(' . count($value) . ' items)';
                    if (is_array($value[0])) {
                        $structure[$key] .= ' of objects';
                    }
                } else {
                    // Associative array - show first few keys
                    $keys = array_keys(array_slice($value, 0, 5));
                    $structure[$key] = 'object{' . implode(', ', $keys);
                    if (count($value) > 5) {
                        $structure[$key] .= ', ...';
                    }
                    $structure[$key] .= '}';
                }
            } elseif (is_object($value)) {
                $structure[$key] = 'object(' . get_class($value) . ')';
            } else {
                $structure[$key] = $type;
            }
        }

        return $structure;
    }

    /**
     * Get recent PHP errors from WordPress debug log.
     */
    public function getRecentErrors(\WP_REST_Request $request): \WP_REST_Response
    {
        $limit = (int) ($request->get_param('limit') ?? 50);
        $filter = $request->get_param('filter') ?? 'ewb'; // Filter for EWB-related errors

        $errors = [];

        // Check debug.log if it exists
        $debugLogPath = WP_CONTENT_DIR . '/debug.log';
        if (file_exists($debugLogPath) && is_readable($debugLogPath)) {
            $lines = file($debugLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines) {
                // Get last N lines
                $lines = array_slice($lines, -($limit * 2));

                foreach ($lines as $line) {
                    // Filter for relevant errors
                    if ($filter === 'all' || stripos($line, $filter) !== false ||
                        stripos($line, 'ewb') !== false ||
                        stripos($line, 'wpos') !== false ||
                        stripos($line, 'elementor') !== false) {
                        $errors[] = $line;
                    }
                }

                $errors = array_slice($errors, -$limit);
            }
        }

        // Also get any transient error logs we've stored
        $storedErrors = get_transient('wpos_recent_errors') ?: [];

        return new \WP_REST_Response([
            'errors' => $errors,
            'stored_errors' => $storedErrors,
            'debug_log_path' => $debugLogPath,
            'debug_log_exists' => file_exists($debugLogPath),
            'wp_debug' => defined('WP_DEBUG') && WP_DEBUG,
            'wp_debug_log' => defined('WP_DEBUG_LOG') && WP_DEBUG_LOG,
        ]);
    }

    /**
     * Find EWB widgets in Elementor data recursively.
     */
    private function findEwbWidgetsInElementorData(array $elements, array &$found = []): array
    {
        foreach ($elements as $element) {
            // Check if this is an EWB widget
            if (isset($element['widgetType']) && strpos($element['widgetType'], 'ewb_') === 0) {
                $widgetName = str_replace('ewb_', '', $element['widgetType']);
                $widget = $this->repository->findByName($widgetName);

                $found[] = [
                    'elementor_id' => $element['id'] ?? null,
                    'widget_type' => $element['widgetType'],
                    'widget_name' => $widgetName,
                    'widget_id' => $widget ? $widget->getId() : null,
                    'widget_exists' => $widget !== null,
                    'settings' => $element['settings'] ?? [],
                ];
            }

            // Recurse into child elements
            if (!empty($element['elements'])) {
                $this->findEwbWidgetsInElementorData($element['elements'], $found);
            }
        }

        return $found;
    }

    /**
     * Analyze a template for common issues.
     */
    private function analyzeTemplate(string $template, string $type): array
    {
        $analysis = [
            'length' => strlen($template),
            'errors' => [],
            'warnings' => [],
        ];

        if ($type === 'html') {
            // Check for forbidden elements
            $forbidden = ['<script', 'onclick=', 'onerror=', 'onload=', 'javascript:'];
            foreach ($forbidden as $pattern) {
                if (stripos($template, $pattern) !== false) {
                    $analysis['errors'][] = "Forbidden pattern found: '$pattern' - use js_template for JavaScript";
                }
            }

            // Check for unclosed Twig tags
            $openTags = preg_match_all('/\{%/', $template);
            $closeTags = preg_match_all('/%\}/', $template);
            if ($openTags !== $closeTags) {
                $analysis['errors'][] = "Mismatched Twig tags: $openTags open vs $closeTags close";
            }

            // Check for unclosed Twig variables
            $openVars = preg_match_all('/\{\{/', $template);
            $closeVars = preg_match_all('/\}\}/', $template);
            if ($openVars !== $closeVars) {
                $analysis['errors'][] = "Mismatched Twig variables: $openVars open vs $closeVars close";
            }

            // Check for missing uc_id scoping
            if (strpos($template, 'class=') !== false && strpos($template, 'id="{{ uc_id }}"') === false) {
                $analysis['warnings'][] = "Consider adding id=\"{{ uc_id }}\" to root element for CSS scoping";
            }
        }

        if ($type === 'css') {
            // Check for missing #{{ uc_id }} scoping
            if (!empty($template) && strpos($template, '#{{ uc_id }}') === false) {
                $analysis['warnings'][] = "CSS should use #{{ uc_id }} prefix for scoping";
            }

            // Check for unclosed braces
            $openBraces = substr_count($template, '{');
            $closeBraces = substr_count($template, '}');
            // Account for Twig tags
            $twigOpen = preg_match_all('/\{\{|\{%/', $template);
            $twigClose = preg_match_all('/\}\}|%\}/', $template);
            $cssOpen = $openBraces - $twigOpen;
            $cssClose = $closeBraces - $twigClose;
            if ($cssOpen !== $cssClose) {
                $analysis['errors'][] = "Mismatched CSS braces: $cssOpen open vs $cssClose close";
            }
        }

        if ($type === 'js') {
            // Check for inline event handlers (should use jQuery binding)
            if (preg_match('/\.(on|bind)\s*\(\s*[\'"]/', $template)) {
                // This is fine - jQuery event binding
            } elseif (strpos($template, 'addEventListener') !== false) {
                $analysis['warnings'][] = "Consider using jQuery for event handling for better Elementor compatibility";
            }

            // Check for unclosed braces
            $openBraces = substr_count($template, '{');
            $closeBraces = substr_count($template, '}');
            if ($openBraces !== $closeBraces) {
                $analysis['warnings'][] = "Potential mismatched JS braces: $openBraces open vs $closeBraces close";
            }
        }

        return $analysis;
    }

    /**
     * Analyze widget controls for issues.
     */
    private function analyzeControls(array $controls): array
    {
        $analysis = [
            'count' => count($controls),
            'errors' => [],
            'warnings' => [],
        ];

        $names = [];
        foreach ($controls as $index => $control) {
            // Check for duplicate names
            $name = $control['name'] ?? null;
            if ($name) {
                if (in_array($name, $names)) {
                    $analysis['errors'][] = "Duplicate control name: '$name'";
                }
                $names[] = $name;
            } else {
                $analysis['errors'][] = "Control at index $index is missing 'name' property";
            }

            // Check for missing type
            if (!isset($control['type'])) {
                $analysis['errors'][] = "Control '$name' is missing 'type' property";
            }

            // Check for missing default on text-like controls
            $textTypes = ['text', 'textarea', 'wysiwyg', 'url'];
            if (isset($control['type']) && in_array($control['type'], $textTypes)) {
                if (!isset($control['default']) || $control['default'] === '') {
                    $analysis['warnings'][] = "Control '$name' (type: {$control['type']}) has no default value - may render empty";
                }
            }
        }

        return $analysis;
    }

    /**
     * Test if a page can be rendered without fatal errors.
     */
    private function testPageRender(int $pageId): array
    {
        $result = [
            'success' => false,
            'error' => null,
            'http_code' => null,
        ];

        $url = get_permalink($pageId);
        if (!$url) {
            $result['error'] = 'Could not get page permalink';
            return $result;
        }

        // Make a HEAD request to check if page loads
        $response = wp_remote_head($url, [
            'timeout' => 10,
            'sslverify' => !(defined('WP_DEBUG') && WP_DEBUG), // Only skip SSL in debug mode
        ]);

        if (is_wp_error($response)) {
            $result['error'] = $response->get_error_message();
            return $result;
        }

        $httpCode = wp_remote_retrieve_response_code($response);
        $result['http_code'] = $httpCode;

        if ($httpCode >= 500) {
            $result['error'] = "Server error (HTTP $httpCode) - likely a critical PHP error";
            return $result;
        }

        if ($httpCode >= 400) {
            $result['error'] = "Client error (HTTP $httpCode)";
            return $result;
        }

        $result['success'] = true;
        return $result;
    }

    /**
     * Get human-readable error type name.
     */
    private function getErrorTypeName(int $errno): string
    {
        $types = [
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            2048 => 'E_STRICT', // the E_STRICT constant itself is deprecated as of PHP 8.4
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
        ];

        return $types[$errno] ?? "UNKNOWN ($errno)";
    }

    // ========================================
    // Widget Revisions
    // ========================================

    /**
     * List all revisions for a widget.
     */
    public function listWidgetRevisions(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgetId = (int) $request->get_param('id');
        $limit = (int) ($request->get_param('limit') ?? 10);

        $widget = $this->repository->getById($widgetId);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $widgetId,
            ], 404);
        }

        $revisionRepo = new \WPOS\Database\RevisionRepository();
        $revisions = $revisionRepo->getRevisions($widgetId, $limit);
        foreach ($revisions as &$revision) {
            $user = $revision['created_by'] ? get_userdata($revision['created_by']) : null;
            $revision['created_by_name'] = $user ? $user->display_name : null;
            // A revision snapshots the whole widget, data-source credentials included.
            if (isset($revision['revision_data']['config'])) {
                $revision['revision_data']['config'] = \WPOS\DataSource\CredentialRedactor::forCurrentCaller($revision['revision_data']['config']);
            }
        }
        unset($revision);

        return new \WP_REST_Response([
            'success' => true,
            'widget_id' => $widgetId,
            'revisions' => $revisions,
            'total' => count($revisions),
        ]);
    }

    /**
     * Rollback widget to a specific revision.
     */
    public function rollbackWidgetRevision(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgetId = (int) $request->get_param('id');
        $body = $request->get_json_params();
        $revisionId = (int) ($body['revision_id'] ?? 0);

        if (!$revisionId) {
            return new \WP_REST_Response([
                'error' => 'revision_id is required',
            ], 400);
        }

        $widget = $this->repository->getById($widgetId);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $widgetId,
            ], 404);
        }

        $success = $this->repository->rollbackToRevision($widgetId, $revisionId);

        if (!$success) {
            return new \WP_REST_Response([
                'error' => 'Failed to rollback widget',
                'widget_id' => $widgetId,
                'revision_id' => $revisionId,
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'widget_id' => $widgetId,
            'revision_id' => $revisionId,
            'message' => 'Widget rolled back successfully',
            // Content is restored; these are not (renaming or deactivating a live widget blanks pages).
            'kept_current' => ['name', 'is_active'],
        ]);
    }

    // ========================================
    // Template Preview
    // ========================================

    /**
     * Preview widget template without creating a widget.
     */
    public function previewTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        $htmlTemplate = $body['html_template'] ?? '';
        $cssTemplate = $body['css_template'] ?? '';
        $jsTemplate = $body['js_template'] ?? '';
        $sampleSettings = $body['sample_settings'] ?? [];
        $sampleItems = $body['sample_items'] ?? [];

        if (empty($htmlTemplate)) {
            return new \WP_REST_Response([
                'error' => 'html_template is required',
            ], 400);
        }

        try {
            // Get the template renderer
            $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);

            // Create a temporary widget object for rendering
            $tempWidgetData = [
                'id' => 0,
                'name' => 'preview_widget',
                'title' => 'Preview Widget',
                'icon' => 'eicon-code',
                'templates' => wp_json_encode([
                    'html' => $this->stripCDATA($htmlTemplate),
                    'css' => $this->stripCDATA($cssTemplate),
                    'js' => $this->stripCDATA($jsTemplate),
                ]),
                'config' => wp_json_encode([
                    'controls' => [],
                    'data_source' => null,
                    'options' => [],
                ]),
                'is_active' => 1,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ];

            $widget = \WPOS\Widget\WidgetDefinition::fromDatabaseRow($tempWidgetData);

            // Render the widget with sample data
            $output = $renderer->render($widget, $sampleSettings, $sampleItems, 'preview_' . uniqid());

            return new \WP_REST_Response([
                'success' => true,
                'html' => $output,
                'length' => strlen($output),
            ]);
        } catch (\Throwable $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'error_line' => $e->getLine(),
            ], 400);
        }
    }

    // ========================================
    // Bulk Operations
    // ========================================

    /**
     * Bulk create widgets (atomic operation).
     *
     * Accepts flat format for easier API usage:
     * - name: widget name (required)
     * - title: widget title (required)
     * - icon: widget icon (optional, defaults to 'eicon-code')
     * - is_active: active status (optional, defaults to true)
     * - html_template, css_template, js_template: template fields
     * - controls, data_source: config fields
     *
     * Transforms to repository format internally.
     */
    public function bulkCreateWidgets(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit
        $rateCheck = $this->rateLimiter->checkLimit('create');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget creations. Please try again later.',
            ], 429);
        }

        $body = $request->get_json_params();
        $widgets = $body['widgets'] ?? [];

        if (empty($widgets) || !is_array($widgets)) {
            return new \WP_REST_Response([
                'error' => 'widgets array is required',
            ], 400);
        }

        // Transform flat format to repository format
        $transformedWidgets = [];
        foreach ($widgets as $widget) {
            if (!is_array($widget) || empty($widget['name']) || empty($widget['title'])) {
                return new \WP_REST_Response([
                    'error' => 'Each widget must have name and title',
                ], 400);
            }
            if (($typeError = WidgetInput::flatError($widget)) !== null) {
                return $this->invalidBody($typeError);
            }

            $transformed = [
                'name' => sanitize_key($widget['name']),
                'title' => sanitize_text_field($widget['title']),
                'icon' => sanitize_key($widget['icon'] ?? 'eicon-code'),
                'is_active' => WidgetInput::bool($widget['is_active'] ?? true) ?? true,
            ];

            // Transform flat template fields to nested templates array
            $hasTemplates = isset($widget['html_template']) || isset($widget['css_template']) || isset($widget['js_template']);
            if ($hasTemplates) {
                $transformed['templates'] = [
                    'html' => $this->stripCDATA($widget['html_template'] ?? ''),
                    'css' => $this->stripCDATA($widget['css_template'] ?? ''),
                    'js' => $this->stripCDATA($widget['js_template'] ?? ''),
                ];
            }

            // Transform flat config fields to nested config array
            $hasConfig = isset($widget['controls']) || isset($widget['data_source']);
            if ($hasConfig) {
                $transformed['config'] = [
                    'controls' => $widget['controls'] ?? [],
                    'data_source' => $widget['data_source'] ?? null,
                    'options' => [],
                ];
            }

            $transformedWidgets[] = $transformed;
        }

        try {
            $results = $this->repository->bulkCreate($transformedWidgets);

            return new \WP_REST_Response([
                'success' => true,
                'results' => $results,
                'total' => count($results),
            ], 201);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'message' => 'Bulk create failed - all changes rolled back',
            ], 500);
        }
    }

    /**
     * Bulk update widgets (atomic operation).
     *
     * Accepts flat format for easier API usage:
     * - id: widget ID (required)
     * - title, icon, is_active: metadata fields
     * - html_template, css_template, js_template: template fields
     * - controls, data_source: config fields
     *
     * Transforms to repository format internally.
     */
    public function bulkUpdateWidgets(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit
        $rateCheck = $this->rateLimiter->checkLimit('update');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many widget updates. Please try again later.',
            ], 429);
        }

        $body = $request->get_json_params();
        $updates = $body['updates'] ?? [];

        if (empty($updates) || !is_array($updates)) {
            return new \WP_REST_Response([
                'error' => 'updates array is required',
            ], 400);
        }

        // Transform flat format to repository format
        $transformedUpdates = [];
        foreach ($updates as $update) {
            if (!is_array($update)) {
                return $this->invalidBody('Each update must be an object');
            }
            if (($typeError = WidgetInput::flatError($update)) !== null) {
                return $this->invalidBody($typeError);
            }
            $widgetId = $update['id'] ?? $update['widget_id'] ?? null;
            if (!$widgetId) {
                continue;
            }

            $transformed = ['widget_id' => (int) $widgetId];

            // Compare-and-swap: refuse the write if the widget moved since the
            // caller read it at this checksum (GET /widgets/checksums).
            if (isset($update['expected_checksum']) && is_string($update['expected_checksum']) && $update['expected_checksum'] !== '') {
                $transformed['expected_checksum'] = $update['expected_checksum'];
            }

            // Metadata fields
            if (isset($update['title'])) {
                $transformed['title'] = $update['title'];
            }
            if (isset($update['icon'])) {
                $transformed['icon'] = $update['icon'];
            }
            if (isset($update['is_active'])) {
                $transformed['is_active'] = WidgetInput::bool($update['is_active']);
            }

            // Template fields - combine into templates array
            $hasTemplates = isset($update['html_template']) || isset($update['css_template']) || isset($update['js_template']);
            if ($hasTemplates) {
                // Get current widget to merge templates (the row, not the cache)
                $current = $this->repository->getFresh((int) $widgetId);
                $currentTemplates = $current ? $current->getTemplates() : [];

                $transformed['templates'] = [
                    'html' => $update['html_template'] ?? ($currentTemplates['html'] ?? ''),
                    'css' => $update['css_template'] ?? ($currentTemplates['css'] ?? ''),
                    'js' => $update['js_template'] ?? ($currentTemplates['js'] ?? ''),
                ];
            }

            // Config fields - combine into config array
            $hasConfig = isset($update['controls']) || isset($update['data_source']);
            if ($hasConfig) {
                // Get current widget to merge config
                $current = $current ?? $this->repository->getFresh((int) $widgetId);
                $currentConfig = $current ? $current->getConfig() : [];

                $transformed['config'] = [
                    'controls' => $update['controls'] ?? ($currentConfig['controls'] ?? []),
                    'data_source' => $update['data_source'] ?? ($currentConfig['data_source'] ?? null),
                    'options' => $currentConfig['options'] ?? [],
                ];
            }

            $transformedUpdates[] = $transformed;
        }

        if (empty($transformedUpdates)) {
            return new \WP_REST_Response([
                'error' => 'No valid updates provided',
            ], 400);
        }

        try {
            $results = $this->repository->bulkUpdate($transformedUpdates);

            return new \WP_REST_Response([
                'success' => true,
                'results' => $results,
                'total' => count($results),
            ]);
        } catch (\WPOS\Database\WidgetConflictException $e) {
            return new \WP_REST_Response([
                'success' => false,
                'code' => 'conflict',
                'error' => $e->getMessage(),
                'widget_id' => $e->widgetId,
                'message' => 'The widget changed since you read it - nothing was written',
            ], 409);
        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'message' => 'Bulk update failed - all changes rolled back',
            ], 500);
        }
    }

    /**
     * Test datasource configuration before creating widget.
     */
    public function testDatasource(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $type = $body['datasource_type'] ?? '';
        $config = $body['config'] ?? [];

        if (empty($type)) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => 'datasource_type is required',
            ], 400);
        }

        // Validate context
        $validator = new \WPOS\DataSource\DataSourceValidator();
        $errors = $validator->validateContext($type, $config);

        if (!empty($errors)) {
            return new \WP_REST_Response([
                'success' => false,
                'errors' => $errors,
                'message' => 'Datasource validation failed',
            ], 400);
        }

        // Try to fetch data from datasource
        try {
            $registry = new \WPOS\DataSource\DataSourceRegistry();
            $source = $registry->getSource($type);

            if (!$source) {
                return new \WP_REST_Response([
                    'success' => false,
                    'error' => "Unknown datasource type: {$type}",
                ], 400);
            }

            // Fetch data
            $items = $source->fetch([], $config);

            // Check for error response
            $hasError = false;
            $errorMessage = '';
            if (is_array($items) && isset($items['error']) && $items['error'] === true) {
                $hasError = true;
                $errorMessage = $items['message'] ?? 'Unknown error';
            }

            // Get sample items (first 3)
            $sampleItems = [];
            if (!$hasError && is_array($items)) {
                $sampleItems = array_slice($items, 0, 3);
            }

            // Get pagination data if supported
            $pagination = null;
            if ($source->supportsPagination()) {
                $pagination = $source->getPaginationData($config);
            }

            return new \WP_REST_Response([
                'success' => !$hasError,
                'datasource_type' => $type,
                'item_count' => $hasError ? 0 : count($items),
                'sample_items' => $sampleItems,
                'pagination' => $pagination,
                'error' => $hasError ? $errorMessage : null,
            ]);

        } catch (\Exception $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'message' => 'Datasource test failed',
            ], 500);
        }
    }

    // ========================================
    // Draft Workflow
    // ========================================

    /**
     * Create a draft widget.
     */
    public function createDraft(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['name']) || empty($body['title'])) {
            return new \WP_REST_Response([
                'error' => 'Name and title are required',
            ], 400);
        }

        // Check if name exists
        if ($this->repository->nameExists($body['name'])) {
            return new \WP_REST_Response([
                'error' => "Widget with name '{$body['name']}' already exists",
            ], 409);
        }

        $data = [
            'name' => sanitize_key($body['name']),
            'title' => sanitize_text_field($body['title']),
            'icon' => sanitize_key($body['icon'] ?? 'eicon-code'),
            'templates' => [
                'html' => '',
                'css' => '',
                'js' => '',
            ],
            'config' => [
                'controls' => [],
                'data_source' => null,
                'options' => [],
            ],
            'is_active' => 0, // Draft starts inactive
        ];

        $draftId = $this->repository->create($data);

        if ($draftId === false) {
            return new \WP_REST_Response([
                'error' => 'Failed to create draft',
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'draft_id' => $draftId,
            'status' => 'draft',
        ], 201);
    }

    /**
     * Update draft template.
     */
    public function updateDraftTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Draft not found',
                'draft_id' => $id,
            ], 404);
        }

        $templates = $widget->getTemplates();
        if (isset($body['html_template'])) {
            $templates['html'] = $this->stripCDATA($body['html_template']);
        }
        if (isset($body['css_template'])) {
            $templates['css'] = $this->stripCDATA($body['css_template']);
        }
        if (isset($body['js_template'])) {
            $templates['js'] = $this->stripCDATA($body['js_template']);
        }

        $result = $this->repository->update($id, ['templates' => $templates]);

        return new \WP_REST_Response([
            'success' => $result,
            'message' => $result ? 'Draft template updated' : 'Failed to update template',
        ]);
    }

    /**
     * Add a control to draft.
     */
    public function addDraftControl(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Draft not found',
                'draft_id' => $id,
            ], 404);
        }

        if (empty($body['control'])) {
            return new \WP_REST_Response([
                'error' => 'control parameter is required',
            ], 400);
        }
        if (!is_array($body['control'])) {
            return $this->invalidBody('control must be an object');
        }

        $config = $widget->getConfig();
        $controls = $config['controls'] ?? [];
        $controls[] = $body['control'];
        $config['controls'] = $controls;

        $result = $this->repository->update($id, ['config' => $config]);

        return new \WP_REST_Response([
            'success' => $result,
            'controls_count' => count($controls),
            'message' => $result ? 'Control added' : 'Failed to add control',
        ]);
    }

    /**
     * Set draft datasource.
     */
    public function setDraftDatasource(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Draft not found',
                'draft_id' => $id,
            ], 404);
        }

        if (!isset($body['datasource_type'])) {
            return new \WP_REST_Response([
                'error' => 'datasource_type is required',
            ], 400);
        }

        $config = $widget->getConfig();
        $config['data_source'] = [
            'type' => $body['datasource_type'],
            'config' => $body['config'] ?? [],
        ];

        $result = $this->repository->update($id, ['config' => $config]);

        return new \WP_REST_Response([
            'success' => $result,
            'message' => $result ? 'Datasource set' : 'Failed to set datasource',
        ]);
    }

    /**
     * Activate a draft widget.
     */
    public function activateWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Draft not found',
                'draft_id' => $id,
            ], 404);
        }

        // Validate widget before activation
        $validator = new WidgetValidator();
        // toArray() is the STORED shape (templates.html, config.controls); the
        // validator reads the flat one, so passing it as-is checked nothing.
        // A stored draft may predate the scoping rule (an import, a seed):
        // unscoped CSS is a warning here, as on import.
        $result = WidgetValidator::scopingAsWarnings($validator->validateWidget(WidgetInput::toFlat($widget->toArray())));

        if (!$result['valid']) {
            // Get first error for top-level message
            $firstError = !empty($result['errors'])
                ? $result['errors'][0]
                : ['message' => 'Widget validation failed'];

            $errorMessage = isset($firstError['line'])
                ? sprintf('%s (line %d)', $firstError['message'], $firstError['line'])
                : $firstError['message'];

            return new \WP_REST_Response([
                'success' => false,
                'error' => $errorMessage,
                'error_type' => $firstError['type'] ?? 'validation_error',
                'errors' => $result['errors'],
                'warnings' => $result['warnings'],
            ], 400);
        }

        // Activate widget
        $updateResult = $this->repository->update($id, ['is_active' => 1]);

        if (!$updateResult) {
            return new \WP_REST_Response([
                'error' => 'Failed to activate widget',
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'widget_id' => $id,
            'message' => 'Widget activated successfully',
        ]);
    }

    // ========================================
    // Template Library
    // ========================================

    /**
     * Get widget templates from library.
     */
    public function getWidgetTemplates(\WP_REST_Request $request): \WP_REST_Response
    {
        $library = new \WPOS\Template\TemplateLibrary();
        $category = $request->get_param('category');

        if ($category) {
            $templates = $library->getByCategory($category);
        } else {
            $templates = $library->getAll();
        }

        return new \WP_REST_Response([
            'success' => true,
            'templates' => $templates,
            'total' => count($templates),
        ]);
    }

    // ========================================
    // Clone, Export, Import
    // ========================================

    /**
     * Clone a widget with a new name.
     */
    public function cloneWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $original = $this->repository->getById($id);
        if (!$original) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        $newName = $body['new_name'] ?? null;
        $newTitle = $body['new_title'] ?? null;

        if (!$newName || !$newTitle) {
            return new \WP_REST_Response([
                'error' => 'new_name and new_title are required',
            ], 400);
        }

        // Check if new name exists
        if ($this->repository->nameExists($newName)) {
            return new \WP_REST_Response([
                'error' => "Widget with name '{$newName}' already exists",
            ], 409);
        }

        $data = $original->toArray();
        $data['name'] = sanitize_key($newName);
        $data['title'] = sanitize_text_field($newTitle);
        $data['is_active'] = 0; // Cloned widget starts as draft
        unset($data['id']);
        unset($data['created_at']);
        unset($data['updated_at']);

        $newId = $this->repository->create($data);

        if ($newId === false) {
            return new \WP_REST_Response([
                'error' => 'Failed to clone widget',
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'cloned_widget_id' => $newId,
            'original_widget_id' => $id,
        ], 201);
    }

    /**
     * Export widget as JSON.
     */
    public function exportWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $widget = $this->repository->getById($id);
        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $id,
            ], 404);
        }

        $exportData = $widget->toArray();
        if (isset($exportData['config'])) {
            $exportData['config'] = \WPOS\DataSource\CredentialRedactor::forCurrentCaller($exportData['config']);
        }

        // Remove internal fields
        unset($exportData['id']);
        unset($exportData['created_at']);
        unset($exportData['updated_at']);

        return new \WP_REST_Response([
            'success' => true,
            'widget_data' => $exportData,
        ]);
    }

    /**
     * Import widget from JSON.
     */
    public function importWidget(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['json_data'])) {
            return new \WP_REST_Response([
                'error' => 'json_data is required',
            ], 400);
        }

        $widgetData = is_string($body['json_data'])
            ? json_decode($body['json_data'], true)
            : $body['json_data'];

        if (!is_array($widgetData) || !isset($widgetData['name'], $widgetData['title'])) {
            return new \WP_REST_Response([
                'error' => 'Invalid widget data',
            ], 400);
        }
        if (($shapeError = WidgetInput::nestedError($widgetData)) !== null) {
            return $this->invalidBody('Invalid widget data: ' . $shapeError);
        }

        // If new_name provided, use it
        if (!empty($body['new_name']) && is_string($body['new_name'])) {
            $widgetData['name'] = sanitize_key($body['new_name']);
        }

        // Check if name exists
        if ($this->repository->nameExists($widgetData['name'])) {
            return new \WP_REST_Response([
                'error' => "Widget with name '{$widgetData['name']}' already exists",
            ], 409);
        }

        // Validate widget data
        $validator = new WidgetValidator();
        // An export carries templates.html / config.controls; the validator
        // reads html_template / controls, so validate the flattened widget.
        // Exports made before the CSS was checked here (every seeded widget's
        // among them) are accepted with a scoping warning, not refused.
        $validation = WidgetValidator::scopingAsWarnings($validator->validateWidget(WidgetInput::toFlat($widgetData)));

        if (!$validation['valid']) {
            // Get first error for top-level message
            $firstError = !empty($validation['errors'])
                ? $validation['errors'][0]
                : ['message' => 'Widget validation failed'];

            $errorMessage = isset($firstError['line'])
                ? sprintf('%s (line %d)', $firstError['message'], $firstError['line'])
                : $firstError['message'];

            return new \WP_REST_Response([
                'success' => false,
                'error' => $errorMessage,
                'error_type' => $firstError['type'] ?? 'validation_error',
                'validation' => $validation,
            ], 400);
        }

        // Clean data
        $data = [
            'name' => sanitize_key($widgetData['name']),
            'title' => sanitize_text_field($widgetData['title']),
            'icon' => sanitize_key($widgetData['icon'] ?? 'eicon-code'),
            'templates' => $widgetData['templates'] ?? ['html' => '', 'css' => '', 'js' => ''],
            'config' => $widgetData['config'] ?? ['controls' => [], 'data_source' => null, 'options' => []],
            'is_active' => 0, // Imported widgets start as draft
        ];

        $widgetId = $this->repository->create($data);

        if ($widgetId === false) {
            return new \WP_REST_Response([
                'error' => 'Failed to import widget',
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'widget_id' => $widgetId,
            'name' => $data['name'],
            'warnings' => $validation['warnings'],
        ], 201);
    }

    // ========================================
    // Diagnostics & Health Monitoring
    // ========================================

    /**
     * Get comprehensive diagnostics for a widget
     */
    public function getDiagnostics(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgetId = (int) $request->get_param('id');
        $widget = $this->repository->getById($widgetId);

        if (!$widget) {
            return new \WP_REST_Response([
                'error' => 'Widget not found',
                'widget_id' => $widgetId,
            ], 404);
        }

        $errorTracker = new \WPOS\Diagnostics\ErrorTracker();

        // Get validation results
        $validator = new \WPOS\Validation\WidgetValidator();
        $validation = $validator->validateWidget([
            'name' => $widget->getName(),
            'title' => $widget->getTitle(),
            'html_template' => $widget->getHtmlTemplate(),
            'css_template' => $widget->getCssTemplate(),
            'js_template' => $widget->getJsTemplate(),
            'controls' => $widget->getControls(),
            'data_source' => $widget->getDataSourceConfig(),
        ]);

        // Test rendering
        $renderingTest = $this->testRenderingWithMetrics($widget);

        // Test datasource if configured
        $datasourceTest = null;
        if ($widget->hasDataSource()) {
            $datasourceTest = $this->testDatasourceConnection($widget);
        }

        // Performance metrics
        $performanceMetrics = $this->measureWidgetPerformance($widget);

        // Get cache status
        $cacheStatus = $this->getCacheStatusForWidget($widgetId);

        // Get recent errors for this widget
        $errors = $errorTracker->getWidgetErrors($widgetId, 10);

        return new \WP_REST_Response([
            'widget' => [
                'id' => $widget->getId(),
                'name' => $widget->getName(),
                'title' => $widget->getTitle(),
                'status' => $widget->isActive() ? 'active' : 'inactive',
            ],
            'validation' => $validation,
            'rendering' => $renderingTest,
            'datasource' => $datasourceTest,
            'performance' => $performanceMetrics,
            'cache' => $cacheStatus,
            'errors' => $errors,
        ]);
    }

    /**
     * Get system-wide health dashboard data
     */
    public function getHealthDashboard(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgets = $this->repository->getAll();
        $errorTracker = new \WPOS\Diagnostics\ErrorTracker();

        $totalWidgets = count($widgets);
        $activeWidgets = count(array_filter($widgets, fn($w) => $w->isActive()));
        $brokenWidgets = $this->countBrokenWidgets($widgets);

        // Performance metrics
        $avgRenderTime = $this->calculateAverageRenderTime($widgets);
        $cacheHitRate = $this->calculateCacheHitRate();
        $slowWidgets = $this->identifySlowWidgets($widgets, 100);

        // Error metrics
        $totalErrors24h = $errorTracker->getErrorCount(24);
        $errorRate = $totalWidgets > 0 ? round(($totalErrors24h / $totalWidgets), 2) : 0;
        $commonErrors = $errorTracker->getCommonErrors(5, 24);
        $errorsByPhase = $errorTracker->getErrorCountByPhase(24);
        $problematicWidgets = $errorTracker->getProblematicWidgets(5, 24);

        // Recommendations
        $recommendations = $this->generateHealthRecommendations([
            'total_widgets' => $totalWidgets,
            'broken_widgets' => $brokenWidgets,
            'total_errors_24h' => $totalErrors24h,
            'slow_widgets' => count($slowWidgets),
            'avg_render_time' => $avgRenderTime,
        ]);

        return new \WP_REST_Response([
            'overview' => [
                'total_widgets' => $totalWidgets,
                'active_widgets' => $activeWidgets,
                'inactive_widgets' => $totalWidgets - $activeWidgets,
                'broken_widgets' => $brokenWidgets,
                'health_score' => $this->calculateHealthScore($totalWidgets, $brokenWidgets, $totalErrors24h),
            ],
            'performance' => [
                'avg_render_time_ms' => $avgRenderTime,
                'cache_hit_rate' => $cacheHitRate,
                'slow_widgets' => $slowWidgets,
            ],
            'errors' => [
                'total_errors_24h' => $totalErrors24h,
                'error_rate' => $errorRate,
                'common_errors' => $commonErrors,
                'errors_by_phase' => $errorsByPhase,
                'problematic_widgets' => $problematicWidgets,
            ],
            'recommendations' => $recommendations,
        ]);
    }

    /**
     * Test rendering with timing metrics
     */
    private function testRenderingWithMetrics($widget): array
    {
        $startTime = microtime(true);
        $result = ['success' => false, 'render_time_ms' => 0, 'error' => null];

        try {
            $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);
            $output = $renderer->render($widget, [], [], 'test_' . uniqid());

            $renderTime = (microtime(true) - $startTime) * 1000;

            $result['success'] = true;
            $result['render_time_ms'] = round($renderTime, 2);
            $result['output_size_bytes'] = strlen($output);
            $result['has_css'] = strpos($output, '<style>') !== false;
            $result['has_js'] = strpos($output, '<script>') !== false;
        } catch (\Exception $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Test datasource connection
     */
    private function testDatasourceConnection($widget): array
    {
        $result = ['success' => false, 'error' => null, 'item_count' => 0];

        try {
            $dsConfig = $widget->getDataSourceConfig();
            $registry = \WPOS\Core\Plugin::instance()->get(\WPOS\DataSource\DataSourceRegistry::class);
            $source = $registry->get($dsConfig['type'] ?? '');

            if (!$source) {
                $result['error'] = 'Unknown datasource type: ' . ($dsConfig['type'] ?? 'none');
                return $result;
            }

            $items = $source->fetch([], $dsConfig['config'] ?? []);
            $result['success'] = true;
            $result['item_count'] = count($items);
        } catch (\Exception $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Measure widget performance (multiple renders)
     */
    private function measureWidgetPerformance($widget): array
    {
        $times = [];
        $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);

        // Warm up
        try {
            $renderer->render($widget, [], [], 'perf_warmup');
        } catch (\Exception $e) {
            return ['error' => 'Failed to render widget: ' . $e->getMessage()];
        }

        // Measure 10 renders
        for ($i = 0; $i < 10; $i++) {
            $start = microtime(true);
            try {
                $renderer->render($widget, [], [], 'perf_test_' . $i);
                $times[] = (microtime(true) - $start) * 1000;
            } catch (\Exception $e) {
                // Skip failed renders
            }
        }

        if (empty($times)) {
            return ['error' => 'All render attempts failed'];
        }

        sort($times);

        return [
            'min_ms' => round($times[0], 2),
            'max_ms' => round($times[count($times) - 1], 2),
            'avg_ms' => round(array_sum($times) / count($times), 2),
            'p95_ms' => round($times[(int) (count($times) * 0.95)], 2),
        ];
    }

    /**
     * Get cache status for a widget
     */
    private function getCacheStatusForWidget(int $widgetId): array
    {
        // Check if cache manager is available
        $cacheManager = new \WPOS\Cache\CacheManager();

        // Generate sample cache keys
        $sampleKeys = [
            'ewb_control_css_' . $widgetId,
            'ewb_responsive_css_' . $widgetId,
        ];

        $cached = 0;
        $total = count($sampleKeys);

        foreach ($sampleKeys as $key) {
            if ($cacheManager->get($key) !== null) {
                $cached++;
            }
        }

        return [
            'cached_items' => $cached,
            'total_items' => $total,
            'cache_hit_rate' => $total > 0 ? round(($cached / $total) * 100, 2) : 0,
        ];
    }

    /**
     * Count broken widgets (validation failures)
     */
    private function countBrokenWidgets(array $widgets): int
    {
        $validator = new \WPOS\Validation\WidgetValidator();
        $broken = 0;

        foreach ($widgets as $widget) {
            $validation = $validator->validateWidget([
                'name' => $widget->getName(),
                'title' => $widget->getTitle(),
                'html_template' => $widget->getHtmlTemplate(),
                'css_template' => $widget->getCssTemplate(),
                'js_template' => $widget->getJsTemplate(),
                'controls' => $widget->getControls(),
                'data_source' => $widget->getDataSourceConfig(),
            ]);

            if (!$validation['valid']) {
                $broken++;
            }
        }

        return $broken;
    }

    /**
     * Calculate average render time across all widgets
     */
    private function calculateAverageRenderTime(array $widgets): float
    {
        if (empty($widgets)) {
            return 0;
        }

        $times = [];
        $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);

        foreach ($widgets as $widget) {
            $start = microtime(true);
            try {
                $renderer->render($widget, [], [], 'avg_test_' . $widget->getId());
                $times[] = (microtime(true) - $start) * 1000;
            } catch (\Exception $e) {
                // Skip failed renders
            }
        }

        return empty($times) ? 0 : round(array_sum($times) / count($times), 2);
    }

    /**
     * Calculate cache hit rate
     */
    private function calculateCacheHitRate(): float
    {
        // Simple approximation - check cache for recent widget renders
        // In production, you'd track this with actual cache statistics
        return 0; // Placeholder
    }

    /**
     * Identify slow widgets (render time > threshold)
     */
    private function identifySlowWidgets(array $widgets, int $thresholdMs): array
    {
        $slowWidgets = [];
        $renderer = \WPOS\Core\Plugin::instance()->get(\WPOS\Template\TemplateRenderer::class);

        foreach ($widgets as $widget) {
            $start = microtime(true);
            try {
                $renderer->render($widget, [], [], 'slow_test_' . $widget->getId());
                $renderTime = (microtime(true) - $start) * 1000;

                if ($renderTime > $thresholdMs) {
                    $slowWidgets[] = [
                        'id' => $widget->getId(),
                        'name' => $widget->getName(),
                        'title' => $widget->getTitle(),
                        'render_time_ms' => round($renderTime, 2),
                    ];
                }
            } catch (\Exception $e) {
                // Skip failed renders
            }
        }

        return $slowWidgets;
    }

    /**
     * Calculate overall health score (0-100)
     */
    private function calculateHealthScore(int $totalWidgets, int $brokenWidgets, int $errors24h): int
    {
        if ($totalWidgets === 0) {
            return 100;
        }

        $brokenPenalty = ($brokenWidgets / $totalWidgets) * 50;
        $errorPenalty = min(($errors24h / $totalWidgets) * 5, 30);

        $score = 100 - $brokenPenalty - $errorPenalty;

        return max(0, min(100, (int) $score));
    }

    /**
     * Generate health recommendations
     */
    private function generateHealthRecommendations(array $metrics): array
    {
        $recommendations = [];

        if ($metrics['broken_widgets'] > 0) {
            $recommendations[] = [
                'type' => 'critical',
                'message' => "Fix {$metrics['broken_widgets']} broken widget(s) - they have validation errors",
                'action' => 'Run diagnostics on each broken widget',
            ];
        }

        if ($metrics['total_errors_24h'] > 10) {
            $recommendations[] = [
                'type' => 'warning',
                'message' => "High error rate: {$metrics['total_errors_24h']} errors in last 24 hours",
                'action' => 'Review common errors and fix underlying issues',
            ];
        }

        if ($metrics['slow_widgets'] > 0) {
            $recommendations[] = [
                'type' => 'optimization',
                'message' => "{$metrics['slow_widgets']} widget(s) are slow to render (>100ms)",
                'action' => 'Optimize templates, reduce datasource complexity, or enable caching',
            ];
        }

        if ($metrics['avg_render_time'] > 50) {
            $recommendations[] = [
                'type' => 'optimization',
                'message' => "Average render time is high: {$metrics['avg_render_time']}ms",
                'action' => 'Consider enabling CSS/JS caching or optimizing templates',
            ];
        }

        if (empty($recommendations)) {
            $recommendations[] = [
                'type' => 'success',
                'message' => 'All widgets are healthy!',
                'action' => 'Continue monitoring widget performance',
            ];
        }

        return $recommendations;
    }

    // ========================================
    // File-Based Sync Operations
    // ========================================

    /**
     * Get checksums for all widgets.
     * Used by the file-based sync system to detect changes.
     */
    public function getWidgetChecksums(\WP_REST_Request $request): \WP_REST_Response
    {
        $widgets = $this->repository->getAll();
        $checksums = [];

        foreach ($widgets as $widget) {
            $checksums[$widget->getName()] = [
                'id' => $widget->getId(),
                'checksum' => \WPOS\Widget\WidgetChecksum::of($widget),
                'updated_at' => $widget->getUpdatedAt(),
            ];
        }

        return new \WP_REST_Response($checksums);
    }

    /**
     * Bulk sync widgets from file-based system.
     * Creates new widgets or updates existing ones.
     */
    public function syncWidgets(\WP_REST_Request $request): \WP_REST_Response
    {
        // SECURITY: Check rate limit
        $rateCheck = $this->rateLimiter->checkLimit('bulk');
        if (!$rateCheck['allowed']) {
            return new \WP_REST_Response([
                'error' => 'Rate limit exceeded',
                'message' => 'Too many sync operations. Please try again later.',
                'limit' => $rateCheck['limit'],
                'reset' => $rateCheck['reset'],
            ], 429);
        }

        $body = $request->get_json_params();
        $widgets = $body['widgets'] ?? [];

        if (empty($widgets) || !is_array($widgets)) {
            return new \WP_REST_Response([
                'error' => 'No widgets provided for sync',
            ], 400);
        }

        $results = [
            'created' => 0,
            'updated' => 0,
            'errors' => [],
            'details' => [],
        ];

        foreach ($widgets as $widgetData) {
            if (!is_array($widgetData) || empty($widgetData['name'])) {
                $results['errors'][] = [
                    'widget' => is_array($widgetData) ? ($widgetData['name'] ?? 'unknown') : 'unknown',
                    'error' => 'Widget name is required',
                ];
                continue;
            }
            if (($typeError = WidgetInput::flatError($widgetData)) !== null) {
                $results['errors'][] = [
                    'widget' => is_string($widgetData['name']) ? $widgetData['name'] : 'unknown',
                    'error' => $typeError,
                ];
                continue;
            }

            // Validate widget
            $validator = new WidgetValidator();
            $validation = $validator->validateWidget([
                'name' => $widgetData['name'],
                'title' => $widgetData['title'] ?? $widgetData['name'],
                'html_template' => $this->stripCDATA($widgetData['html_template'] ?? ''),
                'css_template' => $this->stripCDATA($widgetData['css_template'] ?? ''),
                'js_template' => $this->stripCDATA($widgetData['js_template'] ?? ''),
                'controls' => $widgetData['controls'] ?? [],
                'data_source' => $widgetData['data_source'] ?? null,
            ]);

            if (!$validation['valid']) {
                $firstError = $validation['errors'][0] ?? ['message' => 'Validation failed'];
                $results['errors'][] = [
                    'widget' => $widgetData['name'],
                    'error' => $firstError['message'],
                    'validation' => $validation,
                ];
                continue;
            }

            // Check if widget exists (by name or ID)
            $existingWidget = null;
            if (!empty($widgetData['id'])) {
                $existingWidget = $this->repository->getById((int) $widgetData['id']);
            }
            if (!$existingWidget) {
                $existingWidget = $this->repository->findByName($widgetData['name']);
            }

            try {
                if ($existingWidget) {
                    // Update existing widget
                    $widgetId = $existingWidget->getId();

                    // Update metadata
                    $this->repository->update($widgetId, [
                        'title' => sanitize_text_field($widgetData['title'] ?? $existingWidget->getTitle()),
                        'icon' => sanitize_key($widgetData['icon'] ?? $existingWidget->getIcon()),
                        'is_active' => isset($widgetData['is_active']) ? (WidgetInput::bool($widgetData['is_active']) ? 1 : 0) : ($existingWidget->isActive() ? 1 : 0),
                    ]);

                    // Update templates
                    $this->repository->update($widgetId, [
                        'templates' => [
                            'html' => $this->stripCDATA($widgetData['html_template'] ?? ''),
                            'css' => $this->stripCDATA($widgetData['css_template'] ?? ''),
                            'js' => $this->stripCDATA($widgetData['js_template'] ?? ''),
                        ],
                    ]);

                    // Update config
                    $this->repository->update($widgetId, [
                        'config' => [
                            'controls' => $widgetData['controls'] ?? [],
                            'data_source' => $widgetData['data_source'] ?? null,
                            'options' => [],
                        ],
                    ]);

                    $results['updated']++;
                    $results['details'][] = [
                        'name' => $widgetData['name'],
                        'action' => 'updated',
                        'id' => $widgetId,
                    ];
                } else {
                    // Create new widget
                    $data = [
                        'name' => sanitize_key($widgetData['name']),
                        'title' => sanitize_text_field($widgetData['title'] ?? $widgetData['name']),
                        'icon' => sanitize_key($widgetData['icon'] ?? 'eicon-code'),
                        'templates' => [
                            'html' => $this->stripCDATA($widgetData['html_template'] ?? ''),
                            'css' => $this->stripCDATA($widgetData['css_template'] ?? ''),
                            'js' => $this->stripCDATA($widgetData['js_template'] ?? ''),
                        ],
                        'config' => [
                            'controls' => $widgetData['controls'] ?? [],
                            'data_source' => $widgetData['data_source'] ?? null,
                            'options' => [],
                        ],
                        'is_active' => isset($widgetData['is_active']) ? (WidgetInput::bool($widgetData['is_active']) ? 1 : 0) : 1,
                    ];

                    $widgetId = $this->repository->create($data);

                    if ($widgetId === false) {
                        $results['errors'][] = [
                            'widget' => $widgetData['name'],
                            'error' => 'Failed to create widget',
                        ];
                        continue;
                    }

                    $results['created']++;
                    $results['details'][] = [
                        'name' => $widgetData['name'],
                        'action' => 'created',
                        'id' => $widgetId,
                    ];
                }
            } catch (\Exception $e) {
                $results['errors'][] = [
                    'widget' => $widgetData['name'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        $statusCode = empty($results['errors']) ? 200 : 207; // 207 Multi-Status if some failed

        return new \WP_REST_Response([
            'success' => empty($results['errors']),
            'created' => $results['created'],
            'updated' => $results['updated'],
            'errors' => $results['errors'],
            'details' => $results['details'],
        ], $statusCode);
    }
}
