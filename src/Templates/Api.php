<?php
/**
 * The template snapshot endpoints, for the WPOS backend only.
 *
 *   POST   /wpcursor/v1/templates/snapshot          build one; answers { job, size, sha256, manifest }
 *   GET    /wpcursor/v1/templates/snapshot/{job}    the zip, streamed from disk
 *   DELETE /wpcursor/v1/templates/snapshot/{job}    remove it once it has been collected
 *
 * Credential: the site's MCP key (X-MCP-API-Key), held only by the backend: the same gate as the migration export routes
 * (Chat\Migration\Api::authorizeMcpKey), and for the same reason. A logged-in administrator, a nonce or a scoped MCP token
 * cannot call these. There is no parameter that names a path: a job id is 32 hex characters and resolves only to a file this
 * plugin made in its own work directory.
 *
 * @package WPOS
 */

namespace WPOS\Templates;

use WPOS\Chat\Migration\Api as MigrationApi;

if (!defined('ABSPATH')) {
    exit;
}

final class Api {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    public static function registerRoutesOnInit(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        // an imported template page prints the design it came with, on that page only
        DesignPrint::register();
    }

    public static function registerRoutes(): void {
        register_rest_route(self::REST_NAMESPACE, '/templates/snapshot', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'build'],
            'permission_callback' => [MigrationApi::class, 'authorizeMcpKey'],
        ]);
        // Apply a template (preview or import as drafts). The zip is the request body: it is not JSON, so no JSON args are declared.
        register_rest_route(self::REST_NAMESPACE, '/templates/apply', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'apply'],
            'permission_callback' => [MigrationApi::class, 'authorizeMcpKey'],
        ]);
        // Which builder the site's pages are made with (read-only): the Share form shows it instead of asking.
        register_rest_route(self::REST_NAMESPACE, '/templates/builder', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'detectBuilder'],
            'permission_callback' => [MigrationApi::class, 'authorizeMcpKey'],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/templates/snapshot/(?P<job>[a-f0-9]{32})', [
            [
                'methods'             => 'GET',
                'callback'            => [self::class, 'download'],
                'permission_callback' => [MigrationApi::class, 'authorizeMcpKey'],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [self::class, 'discard'],
                'permission_callback' => [MigrationApi::class, 'authorizeMcpKey'],
            ],
        ]);
    }

    /** @return \WP_REST_Response */
    public static function detectBuilder(\WP_REST_Request $request) {
        // With a page address (what the person typed): that page's builder, so a site that mixes builders is not a problem. Without
        // one: the site-wide answer, exactly as before (older callers).
        $url = $request->get_param('url');
        if (is_string($url) && trim($url) !== '') {
            return new \WP_REST_Response(Builders\Detector::detectPage($url), 200);
        }
        return new \WP_REST_Response(Builders\Detector::detect(), 200);
    }

    /** @return \WP_REST_Response|\WP_Error */
    public static function build(\WP_REST_Request $request) {
        // A snapshot of a large site takes a while; the backend waits for the answer.
        // Raise the limit, never lower it: 0 means unlimited (the CLI default, and what a test run uses), and a 300 second cap
        // would then kill the rest of that process once it is hit.
        $limit = (int) ini_get('max_execution_time');
        if (function_exists('set_time_limit') && $limit !== 0 && $limit < 300) {
            @set_time_limit(300);
        }
        // another builder's template goes through its adapter; Elementor (no builder named) keeps the code below
        $routed = Builders\Router::build($request);
        if ($routed !== null) {
            return $routed;
        }
        $result = SnapshotBuilder::build();
        if (is_wp_error($result)) {
            return $result;
        }
        return new \WP_REST_Response($result, 200);
    }

    /**
     * POST /templates/apply: the body is the template's zip. Headers: X-Apply-Mode (preview | apply), X-Template-Sha256 (the zip's
     * checksum, checked here), X-Apply-Options (base64 of JSON, the user's choices), X-Idempotency-Key (apply only).
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function apply(\WP_REST_Request $request) {
        $body = (string) $request->get_body();
        $sha  = strtolower((string) $request->get_header('X-Template-Sha256'));
        if (preg_match('/^[a-f0-9]{64}$/', $sha) !== 1 || !hash_equals($sha, hash('sha256', $body))) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_CHECKSUM, __('The template file did not arrive intact.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $mode = (string) $request->get_header('X-Apply-Mode');
        if ($mode !== 'preview' && $mode !== 'apply') {
            return new \WP_Error('wpos_apply_mode', __('The request could not be read.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $raw     = base64_decode((string) $request->get_header('X-Apply-Options'), true);
        $decoded = $raw !== false ? json_decode($raw, true) : null;
        $routed  = Builders\Router::apply($request, $body, $mode, $decoded, $mode === 'apply' ? ApplyPlan::jobKey((string) $request->get_header('X-Idempotency-Key')) : '');
        if ($routed !== null) {
            return $routed;
        }
        $options = ApplyPlan::options($decoded);
        $result  = ApplyRunner::handle($body, $mode, $options, $mode === 'apply' ? ApplyPlan::jobKey((string) $request->get_header('X-Idempotency-Key')) : '');
        if (is_wp_error($result)) {
            return $result;
        }
        return new \WP_REST_Response($result, 200);
    }

    /** Streams the zip and ends the request: a REST body would JSON-encode it. */
    public static function download(\WP_REST_Request $request) {
        $path = SnapshotBuilder::pathFor((string) $request['job']);
        if ($path === null) {
            return new \WP_Error('wpos_template_gone', __('That snapshot is no longer here.', 'ai-agent-for-wpos'), ['status' => 404]);
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Length: ' . (int) filesize($path));
        header('Content-Disposition: attachment; filename="template-snapshot.zip"');
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams the plugin-generated snapshot zip to the browser without loading it into memory.
        readfile($path);
        exit;
    }

    public static function discard(\WP_REST_Request $request) {
        $job = (string) $request['job'];
        // WordPress matches routes case-insensitively, so an upper-case id reaches this handler although the route asks for lower-case hex:
        // refuse it here, as the download route does (it never names a job that was not issued).
        if (!SnapshotPlan::jobIdValid($job)) {
            return new \WP_Error('wpos_template_gone', __('That snapshot is no longer here.', 'ai-agent-for-wpos'), ['status' => 404]);
        }
        return new \WP_REST_Response(['discarded' => SnapshotBuilder::discard($job)], 200);
    }
}
