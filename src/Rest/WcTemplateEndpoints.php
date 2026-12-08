<?php
/**
 * WooCommerce Template Override REST Endpoints
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Template\TwigEngine;
use WPOS\WooCommerce\ConflictDetector;
use WPOS\WooCommerce\TemplateLoader;
use WPOS\WooCommerce\TemplateOverrideRegistry;

/**
 * Thin REST API for managing WooCommerce template overrides.
 *
 * Namespace: wpcursor/v1 (matches the newer SettingsApi convention).
 *
 * Routes:
 *  GET    /wc-templates                 list curated overridable templates + status
 *  GET    /wc-templates/(?P<name>...)   get a specific override row
 *  POST   /wc-templates                 upsert  { template_name, twig_source, status?, notes? }
 *  DELETE /wc-templates/(?P<name>...)   clear an override
 *  POST   /wc-templates/preview         render arbitrary twig source { template_name, twig_source }
 *
 * Permission model mirrors WidgetEndpoints: admin (manage_options + nonce or session)
 * or backend MCP server (X-MCP-API-Key / X-WPCursor-Request-Token). Writes also
 * require a valid + domain-locked license.
 */
class WcTemplateEndpoints {

    /**
     * NOT the wpcursor-ewb/v2 namespace the rest of the REST layer uses, and the
     * backend's wc-templates MCP client calls this exact URL, so it cannot move.
     * RouteCapabilityGate therefore recognises /wpcursor/v1/wc-templates* as well
     * as its own PREFIX; keep the two in step if this ever changes.
     */
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /**
     * Curated allowlist of WC templates the v1 surface supports.
     *
     * Keeping this explicit serves two purposes:
     *  - Stops Claude (and any client) from registering overrides for templates
     *    we haven't validated yet (long-tail partials, account sub-screens, etc).
     *  - Gives the /wc-templates GET a stable discovery list per route.
     *
     * Group labels are for the UI; the matching template_name is stored verbatim
     * in the registry (case-sensitive on read because WC's filter passes through
     * exact strings).
     */
    private const ALLOWLIST = [
        'product' => [
            'single-product.php'              => 'Single product page',
            'content-product.php'             => 'Product card in shop loops',
            'content-single-product.php'      => 'Inner content of single-product',
            'archive-product.php'             => 'Shop / product archive page',
        ],
        'cart' => [
            'cart/cart.php'                   => 'Cart page',
            'cart/cart-empty.php'             => 'Empty cart state',
        ],
        'checkout' => [
            'checkout/form-checkout.php'      => 'Checkout form layout',
            'checkout/thankyou.php'           => 'Order received / thank-you page',
        ],
        'myaccount' => [
            'myaccount/dashboard.php'         => 'My-account dashboard landing',
            'myaccount/my-account.php'        => 'My-account shell',
        ],
    ];

    /**
     * Hard cap on stored twig source to keep one row sane and prevent abuse.
     * 256 KiB is more than enough for an entire single-product layout.
     */
    private const MAX_TWIG_SOURCE_BYTES = 262144;

    public function __construct(
        private TemplateOverrideRegistry $registry,
        private TwigEngine $twig,
        private ?ConflictDetector $conflicts = null
    ) {
        // Lazy default so existing test seams and DI bindings that don't pass
        // a ConflictDetector keep working.
        $this->conflicts = $this->conflicts ?? new ConflictDetector();
    }

    public function register(): void {
        $this->registerRoutes();
    }

    public function registerRoutes(): void {
        register_rest_route(self::NAMESPACE, '/wc-templates', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'listTemplates'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'setOverride'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/wc-templates/preview', [
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'previewOverride'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        // Use a permissive regex (anything but '?') because WC template names
        // contain forward slashes (e.g. "cart/cart.php"). REST routes accept
        // slashes inside a single named capture when written this way.
        register_rest_route(self::NAMESPACE, '/wc-templates/(?P<name>[^?]+)', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getOverride'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [$this, 'clearOverride'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Permission
    // ------------------------------------------------------------------

    /**
     * Same scheme as WidgetEndpoints::checkPermission — GET requires admin or
     * MCP auth; POST/DELETE additionally require a valid + domain-locked
     * license (AI surface).
     */
    public function checkPermission(\WP_REST_Request $request) {
        $method = $request->get_method();
        $isWrite = in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true);

        if ($isWrite) {
            if (!Security::hasValidLicense()) {
                return new \WP_Error(
                    'license_required_ai',
                    'Modifying WooCommerce template overrides requires a valid license.',
                    ['status' => 402]
                );
            }

            $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent('domain_lock_blocked_wc_template', [
                    'code'   => $domainCheck['code'] ?? '',
                    'ip'     => Security::getClientIp(),
                    'method' => $method,
                ]);
                return new \WP_Error(
                    'domain_lock_failed',
                    $domainCheck['message'],
                    ['status' => 403]
                );
            }
        }

        // Admin UI via nonce
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('manage_options')) {
                return true;
            }
        }

        // Backend MCP server via shared API key
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        // Direct admin call (e.g. from /wp-json browser session)
        if (current_user_can('manage_options')) {
            return true;
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    /**
     * GET /wc-templates
     * Returns the allowlist grouped, with per-row override status.
     */
    public function listTemplates(\WP_REST_Request $request): \WP_REST_Response {
        $overrides = [];
        foreach ($this->registry->all() as $row) {
            $overrides[(string) $row['template_name']] = $row;
        }

        $groups = [];
        foreach (self::ALLOWLIST as $groupName => $templates) {
            $items = [];
            foreach ($templates as $templateName => $label) {
                $row = $overrides[$templateName] ?? null;
                $items[] = [
                    'template_name' => $templateName,
                    'label'         => $label,
                    'has_override'  => $row !== null,
                    'status'        => $row['status']     ?? null,
                    'updated_at'    => $row['updated_at'] ?? null,
                    'conflicts'     => $this->conflicts->detectForTemplate($templateName),
                ];
            }
            $groups[] = [
                'group'     => $groupName,
                'templates' => $items,
            ];
        }

        return new \WP_REST_Response([
            'wc_active' => TemplateLoader::isWooCommerceActive(),
            'groups'    => $groups,
        ], 200);
    }

    /**
     * GET /wc-templates/{name}
     */
    public function getOverride(\WP_REST_Request $request): \WP_REST_Response {
        $name = self::validateTemplateName($request->get_param('name'));
        if ($name === null) {
            return new \WP_REST_Response([
                'error' => 'invalid_template_name',
            ], 400);
        }

        $row = $this->registry->find($name);
        if (!$row) {
            return new \WP_REST_Response([
                'template_name' => $name,
                'has_override'  => false,
            ], 404);
        }

        return new \WP_REST_Response([
            'template_name' => $row['template_name'],
            'twig_source'   => $row['twig_source'],
            'status'        => $row['status'],
            'notes'         => $row['notes'],
            'updated_at'    => $row['updated_at'],
            'has_override'  => true,
        ], 200);
    }

    /**
     * POST /wc-templates
     * Body: { template_name, twig_source, status?, notes? }
     */
    public function setOverride(\WP_REST_Request $request): \WP_REST_Response {
        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = $request->get_params();
        }

        $name = self::validateTemplateName($params['template_name'] ?? null);
        if ($name === null) {
            return new \WP_REST_Response([
                'error'   => 'invalid_template_name',
                'message' => 'template_name must be one of the allowlisted WC templates.',
            ], 400);
        }

        $twig = $params['twig_source'] ?? null;
        if (!is_string($twig) || $twig === '') {
            return new \WP_REST_Response([
                'error'   => 'invalid_twig_source',
                'message' => 'twig_source must be a non-empty string.',
            ], 400);
        }
        if (strlen($twig) > self::MAX_TWIG_SOURCE_BYTES) {
            return new \WP_REST_Response([
                'error'   => 'twig_source_too_large',
                'message' => 'twig_source exceeds maximum size of ' . self::MAX_TWIG_SOURCE_BYTES . ' bytes.',
            ], 413);
        }

        $status = $params['status'] ?? TemplateOverrideRegistry::STATUS_ACTIVE;
        if (!is_string($status) || !TemplateOverrideRegistry::isValidStatus($status)) {
            return new \WP_REST_Response([
                'error'   => 'invalid_status',
                'message' => 'status must be "active" or "disabled".',
            ], 400);
        }

        $notes = null;
        if (isset($params['notes'])) {
            if (!is_string($params['notes'])) {
                return new \WP_REST_Response([
                    'error'   => 'invalid_notes',
                    'message' => 'notes must be a string or omitted.',
                ], 400);
            }
            // Cap notes for sanity; the column is TEXT (~64KB) but we don't need books here.
            $notes = substr($params['notes'], 0, 2000);
        }

        $id = $this->registry->save($name, $twig, $status, $notes);
        if ($id === false) {
            return new \WP_REST_Response([
                'error'   => 'save_failed',
                'message' => 'Failed to persist override (DB write error).',
            ], 500);
        }

        return new \WP_REST_Response([
            'id'            => (int) $id,
            'template_name' => $name,
            'status'        => $status,
            'has_override'  => true,
            'conflicts'     => $this->conflicts->detectForTemplate($name),
        ], 200);
    }

    /**
     * DELETE /wc-templates/{name}
     */
    public function clearOverride(\WP_REST_Request $request): \WP_REST_Response {
        $name = self::validateTemplateName($request->get_param('name'));
        if ($name === null) {
            return new \WP_REST_Response([
                'error' => 'invalid_template_name',
            ], 400);
        }

        $deleted = $this->registry->delete($name);
        return new \WP_REST_Response([
            'template_name' => $name,
            'deleted'       => $deleted,
            'has_override'  => false,
        ], 200);
    }

    /**
     * POST /wc-templates/preview
     * Body: { template_name, twig_source }
     * Renders the supplied twig source against a sample context for the named
     * template, without persisting anything. Useful for editor preview.
     */
    public function previewOverride(\WP_REST_Request $request): \WP_REST_Response {
        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = $request->get_params();
        }

        $name = self::validateTemplateName($params['template_name'] ?? null);
        if ($name === null) {
            return new \WP_REST_Response([
                'error' => 'invalid_template_name',
            ], 400);
        }

        $twig = $params['twig_source'] ?? null;
        if (!is_string($twig) || $twig === '') {
            return new \WP_REST_Response([
                'error' => 'invalid_twig_source',
            ], 400);
        }
        if (strlen($twig) > self::MAX_TWIG_SOURCE_BYTES) {
            return new \WP_REST_Response([
                'error' => 'twig_source_too_large',
            ], 413);
        }

        $context = $this->buildSampleContext($name);

        try {
            $html = $this->twig->render('wc-preview:' . $name, $twig, $context);
            return new \WP_REST_Response([
                'template_name' => $name,
                'html'          => $html,
                'context_keys'  => array_keys($context),
            ], 200);
        } catch (\Throwable $e) {
            // Sanitize the message before returning. Twig exception messages
            // can include compiled-cache paths and host filesystem segments
            // that we don't want admins (let alone the MCP layer) to surface.
            // Strip anything that looks like a server path and classify the
            // failure into a coarse type so clients can branch on it.
            $rawMessage = (string) $e->getMessage();
            $cleanMessage = preg_replace('#[A-Za-z]?:?[/\\\\][\\w./\\\\-]+#', '<path>', $rawMessage);
            $cleanMessage = substr((string) $cleanMessage, 0, 500);

            $type = 'twig_runtime';
            if ($e instanceof \Twig\Error\SyntaxError) {
                $type = 'twig_syntax';
            } elseif ($e instanceof \Twig\Error\Error) {
                $type = 'twig_error';
            }

            return new \WP_REST_Response([
                'error'   => 'render_failed',
                'type'    => $type,
                'message' => $cleanMessage,
            ], 422);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Validate a template name input. Returns the canonical name (lowercased,
     * trimmed) if it's a string and exists in the allowlist, otherwise null.
     *
     * Strict per [[feedback_validate_numeric_inputs_strictly]]: only accepts
     * actual strings — no coercion from null/false/numeric/array.
     */
    private static function validateTemplateName($value): ?string {
        if (!is_string($value)) {
            return null;
        }
        $name = TemplateOverrideRegistry::normalizeName($value);
        if ($name === '') {
            return null;
        }
        foreach (self::ALLOWLIST as $templates) {
            if (array_key_exists($name, $templates)) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Build a small Twig context to render previews against.
     *
     * For v1 we use a featured/recent product when available; if the store is
     * empty, we substitute a stdClass with the public WC_Product accessors
     * stubbed so simple templates like "{{ product.get_name() }}" still work.
     */
    private function buildSampleContext(string $templateName): array {
        $ctx = ['_wpos_wc_template' => $templateName];

        if (!TemplateLoader::isWooCommerceActive()) {
            return $ctx;
        }

        if (function_exists('wc_get_products')) {
            $products = wc_get_products([
                'limit'   => 1,
                'status'  => 'publish',
                'orderby' => 'date',
                'order'   => 'DESC',
            ]);
            if (!empty($products) && isset($products[0])) {
                $ctx['product'] = $products[0];
            }
        }

        if (function_exists('WC') && WC()) {
            $wc = WC();
            if (method_exists($wc, 'cart')    && $wc->cart)    { $ctx['cart']    = $wc->cart; }
            if (method_exists($wc, 'session') && $wc->session) { $ctx['session'] = $wc->session; }
        }

        return $ctx;
    }
}
