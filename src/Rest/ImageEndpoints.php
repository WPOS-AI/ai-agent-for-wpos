<?php
/**
 * Image Optimization REST Endpoints
 *
 * Provides endpoints for server-side image optimization via the backend
 * MCP server (Sharp). Supports compress, convert (WebP/AVIF), resize,
 * backup originals, and restore.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\ElementorEngine\Document\NodeVersions;

class ImageEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /** Rows per reference query; the list is a pointer for the agent, not an audit. */
    private const REFERENCE_SCAN_LIMIT = 200;

    public function __construct()
    {
    }

    /**
     * Register the REST API routes.
     */
    public function register(): void
    {
        $this->registerRoutes();
    }

    /**
     * Register all image routes.
     */
    public function registerRoutes(): void
    {
        // List images with optimization status
        register_rest_route(self::NAMESPACE, '/images', [
            'methods' => 'GET',
            'callback' => [$this, 'listImages'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Single image details
        register_rest_route(self::NAMESPACE, '/images/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getImage'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Download original binary for processing
        register_rest_route(self::NAMESPACE, '/images/(?P<id>\d+)/download', [
            'methods' => 'GET',
            'callback' => [$this, 'downloadImage'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Accept optimized image back
        register_rest_route(self::NAMESPACE, '/images/(?P<id>\d+)/optimized', [
            'methods' => 'POST',
            'callback' => [$this, 'uploadOptimized'],
            'permission_callback' => [$this, 'checkServicePermission'],
        ]);

        // Restore from backup
        register_rest_route(self::NAMESPACE, '/images/(?P<id>\d+)/restore', [
            'methods' => 'POST',
            'callback' => [$this, 'restoreOriginal'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Aggregate stats
        register_rest_route(self::NAMESPACE, '/images/stats', [
            'methods' => 'GET',
            'callback' => [$this, 'getStats'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    /**
     * Permission callback for POST /images/{id}/optimized. Compression runs on
     * the WPOS service (the backend downloads the original, compresses it and
     * posts the result here), so receiving that result keeps the licence +
     * domain-lock gate, then applies the normal authentication.
     */
    public function checkServicePermission(\WP_REST_Request $request)
    {
        if (!Security::hasValidLicense()) {
            return new \WP_Error(
                'license_required_ai',
                'Image optimization runs on the WPOS service and requires a valid license.',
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
     * Permission callback for the local routes (list, details, download, stats,
     * and restoring an original from its local backup). They never call the
     * WPOS service, so they are not licence-gated (WordPress.org guideline 5).
     * Three auth methods: X-WP-Nonce, X-MCP-API-Key, X-WPCursor-Request-Token.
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

        // Allow logged-in admin users even without nonce (for direct REST calls)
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
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * GET /v2/images — List images with optimization status.
     * Query params: filter (all|optimized|unoptimized), per_page, page, search
     */
    public function listImages(\WP_REST_Request $request): \WP_REST_Response
    {
        $filter = $request->get_param('filter') ?: 'all';
        $perPage = (int) ($request->get_param('per_page') ?: 20);
        $page = (int) ($request->get_param('page') ?: 1);
        $search = $request->get_param('search') ?: '';

        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $args = [
            'post_type'      => 'attachment',
            'post_mime_type' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'],
            'post_status'    => 'inherit',
            'posts_per_page' => $perPage,
            'paged'          => $page,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];

        if ($search) {
            $args['s'] = $search;
        }

        // Apply optimization filter via meta_query
        if ($filter === 'optimized') {
            $args['meta_query'] = [
                [
                    'key'     => '_wpos_optimized',
                    'value'   => '1',
                    'compare' => '=',
                ],
            ];
        } elseif ($filter === 'unoptimized') {
            $args['meta_query'] = [
                'relation' => 'OR',
                [
                    'key'     => '_wpos_optimized',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key'     => '_wpos_optimized',
                    'value'   => '0',
                    'compare' => '=',
                ],
            ];
        }

        $query = new \WP_Query($args);
        $images = [];

        foreach ($query->posts as $post) {
            $images[] = $this->formatImageData($post);
        }

        return new \WP_REST_Response([
            'images'     => $images,
            'total'      => (int) $query->found_posts,
            'page'       => $page,
            'per_page'   => $perPage,
            'total_pages' => (int) ceil($query->found_posts / $perPage),
        ], 200);
    }

    /**
     * GET /v2/images/{id} — Single image optimization details.
     */
    public function getImage(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment' || strpos($post->post_mime_type, 'image/') !== 0) {
            return new \WP_REST_Response(['error' => 'Image not found'], 404);
        }

        return new \WP_REST_Response($this->formatImageData($post), 200);
    }

    /**
     * GET /v2/images/{id}/download — Serve original binary to backend for processing.
     */
    public function downloadImage(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment' || strpos($post->post_mime_type, 'image/') !== 0) {
            return new \WP_REST_Response(['error' => 'Image not found'], 404);
        }

        $filePath = get_attached_file($id);
        if (!$filePath || !file_exists($filePath)) {
            return new \WP_REST_Response(['error' => 'Image file not found on disk'], 404);
        }

        // Prevent memory exhaustion on very large files
        $maxSize = 20 * 1024 * 1024; // 20MB
        if (filesize($filePath) > $maxSize) {
            return new \WP_REST_Response(['error' => 'Image too large for direct download (max 20MB)'], 413);
        }

        $fileContent = file_get_contents($filePath);
        if ($fileContent === false) {
            return new \WP_REST_Response(['error' => 'Failed to read image file'], 500);
        }

        // Return base64-encoded binary with metadata
        return new \WP_REST_Response([
            'id'        => $id,
            'filename'  => basename($filePath),
            'mime_type' => $post->post_mime_type,
            'size'      => filesize($filePath),
            'data'      => base64_encode($fileContent),
        ], 200);
    }

    /**
     * POST /v2/images/{id}/optimized — Accept optimized image back.
     * Backs up original, replaces with optimized version, updates metadata.
     *
     * Body: { data (base64), filename, mime_type, original_size, optimized_size, format,
     *         rewrite_references (bool, default false), delete_original (bool, default false),
     *         scan_references (bool, default true) }
     *
     * Same mime type: the file is overwritten in place under its own name and
     * extension (photo.jpeg stays photo.jpeg), so no URL changes.
     *
     * A format change (e.g. jpg -> webp) gives the attachment a new full-size
     * URL. Posts, Elementor data, block attributes and widgets that hardcode the
     * old URL are not updated by WordPress, so the old file is KEPT on disk by
     * default and the response lists what still points at it (PG-061). The
     * kept files are recorded in _wpos_kept_files and removed with the
     * attachment. rewrite_references repoints post_content and _elementor_data;
     * widgets are listed, never rewritten. delete_original removes the old file
     * only when rewrite_references is set and nothing found still points at it.
     * scan_references=false skips the reference scan (bulk runs on big sites);
     * the old file is then always kept and rewrite_references is refused.
     *
     * A conversion to WebP/AVIF is refused when this server's image editor
     * (GD/Imagick) cannot write that format: WordPress would otherwise store
     * the full-size file with no sub-sizes.
     *
     * Undo caveat: after delete_original, undoing the reference rewrite (WPOS
     * undo or post revisions) points that content back at a file that no
     * longer exists. Use the restore route instead: it recreates the original
     * file from the backup and rewrites references back.
     */
    public function uploadOptimized(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment' || strpos($post->post_mime_type, 'image/') !== 0) {
            return new \WP_REST_Response(['error' => 'Image not found'], 404);
        }

        $data = $request->get_param('data');
        $filename = $request->get_param('filename');
        $mimeType = $request->get_param('mime_type');
        $originalSize = (int) $request->get_param('original_size');
        $optimizedSize = (int) $request->get_param('optimized_size');
        $format = $request->get_param('format') ?: 'original';
        $rewriteReferences = rest_sanitize_boolean($request->get_param('rewrite_references') ?? false);
        $deleteOriginal = rest_sanitize_boolean($request->get_param('delete_original') ?? false);
        $scanReferences = rest_sanitize_boolean($request->get_param('scan_references') ?? true);

        if ($deleteOriginal && !$rewriteReferences) {
            return new \WP_REST_Response([
                'error' => 'delete_original requires rewrite_references: the old file is only removed after the references to it have been repointed',
            ], 400);
        }

        if ($rewriteReferences && !$scanReferences) {
            return new \WP_REST_Response([
                'error' => 'rewrite_references needs the reference scan: drop scan_references=false',
            ], 400);
        }

        $currentMime = (string) $post->post_mime_type;
        $targetMime = $mimeType ?: $currentMime;
        $mimeChanged = $targetMime !== $currentMime;

        // Without editor support WordPress keeps the full-size file but cannot
        // generate a single sub-size, so every srcset/thumbnail would be lost.
        if ($mimeChanged && in_array($targetMime, ['image/webp', 'image/avif'], true)
            && !wp_image_editor_supports(['mime_type' => $targetMime])) {
            return new \WP_REST_Response([
                'error' => 'This server\'s image editor (GD/Imagick) cannot write ' . $targetMime
                    . ', so WordPress could not generate thumbnails for it. Nothing was changed. Use format "original" to compress without converting.',
                'code'  => 'image_format_unsupported',
            ], 422);
        }

        if (empty($data)) {
            return new \WP_REST_Response(['error' => 'Missing image data'], 400);
        }

        $binaryData = base64_decode($data, true);
        if ($binaryData === false) {
            return new \WP_REST_Response(['error' => 'Invalid base64 data'], 400);
        }

        $originalPath = get_attached_file($id);
        if (!$originalPath || !file_exists($originalPath)) {
            return new \WP_REST_Response(['error' => 'Original image file not found'], 404);
        }

        // Capture original file size BEFORE any file operations (file may be deleted later on format change)
        $originalFileSize = filesize($originalPath);
        $previousUrl = (string) wp_get_attachment_url($id);

        $dir = dirname($originalPath);
        $pathInfo = pathinfo($originalPath);

        // Backup original (only if not already backed up)
        $backupPath = get_post_meta($id, '_wpos_original_backup', true);
        if (empty($backupPath) || !file_exists($dir . '/' . $backupPath)) {
            $backupFilename = $pathInfo['filename'] . '-original.' . $pathInfo['extension'];
            $backupFullPath = $dir . '/' . $backupFilename;

            if (!copy($originalPath, $backupFullPath)) {
                return new \WP_REST_Response(['error' => 'Failed to backup original image'], 500);
            }

            update_post_meta($id, '_wpos_original_backup', $backupFilename);
        }

        // Same mime type: overwrite in place, keeping the file's own extension
        // (.jpeg/.JPG stay as they are), so the URL does not change. A format
        // change gets a new name that is unique in the directory, so it never
        // overwrites another attachment's photo.webp or its sub-sizes.
        if ($mimeChanged) {
            $newFilename = wp_unique_filename($dir, $pathInfo['filename'] . '.' . $this->mimeToExtension($targetMime));
            $newPath = $dir . '/' . $newFilename;
        } else {
            $newPath = $originalPath;
        }

        $filesBefore = $this->attachmentFiles($id);

        // Write optimized image
        if (file_put_contents($newPath, $binaryData) === false) {
            return new \WP_REST_Response(['error' => 'Failed to write optimized image'], 500);
        }

        // A format change leaves the old file in place (PG-061): content that
        // hardcodes its URL keeps working. It is only removed further down, on
        // request, once nothing found still references it.
        $formatChanged = $newPath !== $originalPath;

        // Update attachment metadata
        update_attached_file($id, $newPath);

        if ($mimeType) {
            wp_update_post([
                'ID'             => $id,
                'post_mime_type' => $mimeType,
            ]);
        }

        // Regenerate thumbnails (requires admin image functions in REST context)
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $metadata = wp_generate_attachment_metadata($id, $newPath);
        wp_update_attachment_metadata($id, $metadata);

        // Store optimization metadata
        update_post_meta($id, '_wpos_optimized', '1');
        // Only set original_size/format on first optimization (preserve true original values on re-optimize)
        $existingOriginalSize = get_post_meta($id, '_wpos_original_size', true);
        if (empty($existingOriginalSize)) {
            update_post_meta($id, '_wpos_original_size', $originalSize ?: $originalFileSize);
            update_post_meta($id, '_wpos_original_format', $post->post_mime_type);
        }
        update_post_meta($id, '_wpos_optimized_size', $optimizedSize ?: strlen($binaryData));
        update_post_meta($id, '_wpos_optimized_format', $mimeType ?: $post->post_mime_type);
        update_post_meta($id, '_wpos_optimized_at', gmdate('c'));

        $response = [
            'success'        => true,
            'id'             => $id,
            'original_size'  => (int) get_post_meta($id, '_wpos_original_size', true),
            'optimized_size' => (int) get_post_meta($id, '_wpos_optimized_size', true),
            'savings_bytes'  => (int) get_post_meta($id, '_wpos_original_size', true) - (int) get_post_meta($id, '_wpos_optimized_size', true),
            'format'         => $mimeType ?: $post->post_mime_type,
        ];

        if ($formatChanged) {
            $response = array_merge($response, $this->handleUrlChange(
                $id,
                $previousUrl,
                (string) wp_get_attachment_url($id),
                $originalPath,
                $rewriteReferences,
                $deleteOriginal,
                $scanReferences
            ));
            if (!empty($response['references_rewritten'])) {
                update_post_meta($id, '_wpos_references_rewritten', '1');
            }
        }

        $this->trackKeptFiles($id, $filesBefore);

        return new \WP_REST_Response($response, 200);
    }

    /**
     * After a format change: find (and optionally repoint) what still uses the
     * old full-size URL, then decide whether the old file may go.
     *
     * Scanned once per conversion: post_content and _elementor_data of every
     * non-revision post, and the widget table's templates/config. A rewrite
     * reuses that scan; it only rescans when a query hit the row limit. Not
     * scanned: theme CSS, options and other meta, which is why the old file is
     * kept unless asked otherwise.
     */
    private function handleUrlChange(
        int $attachmentId,
        string $previousUrl,
        string $newUrl,
        string $originalPath,
        bool $rewrite,
        bool $deleteOriginal,
        bool $scan = true
    ): array {
        $result = [
            'previous_url' => $previousUrl,
            'url'          => $newUrl,
        ];

        if (!$scan || $previousUrl === '') {
            $result['original_kept'] = true;
            $result['original_kept_reason'] = 'kept: the reference scan was skipped, so nothing is known about what uses the old URL';
            $result['references_scanned'] = false;
            return $result;
        }

        [$remaining, $rewritten] = $this->scanAndRewrite($attachmentId, $previousUrl, $rewrite && $newUrl !== '' ? $newUrl : null);
        if ($rewrite && $newUrl !== '') {
            $result['references_rewritten'] = $rewritten;
        }
        $result['references'] = $remaining;

        $remainingCount = count($remaining['posts']) + count($remaining['widgets']);
        $originalKept = true;
        if ($deleteOriginal && $remainingCount === 0 && file_exists($originalPath)) {
            $originalKept = !\WPOS\Support\Files::delete($originalPath);
        }
        $result['original_kept'] = $originalKept;

        if ($originalKept) {
            $result['original_kept_reason'] = !$deleteOriginal
                ? 'kept by default so content that hardcodes the old URL keeps working'
                : ($remainingCount > 0
                    ? 'not deleted: ' . $remainingCount . ' reference(s) still use the old URL (see references)'
                    : 'not deleted: the old file could not be removed');
        } else {
            $result['original_deleted_note'] = 'The old file is gone. Undoing the reference rewrite (WPOS undo or a post revision) would point that content '
                . 'back at the missing file: use restore_original_image instead, which recreates it from the backup and rewrites references back.';
        }
        $result['references_note'] = 'Scanned post_content, _elementor_data and WPOS widgets for the old full-size URL. '
            . 'Theme CSS, options and other post meta are not scanned. Widgets are never rewritten automatically: repoint them with the widget tools.';

        return $result;
    }

    /**
     * One reference scan for $url, plus an optional rewrite to $newUrl that
     * reuses it. Returns what still uses $url afterwards and the writes made.
     * A rescan happens only when a query hit REFERENCE_SCAN_LIMIT, because then
     * rows beyond the limit were never seen.
     *
     * @return array{0: array{posts: list<array>, widgets: list<array>}, 1: list<array{id:int,field:string,replacements:int}>}
     */
    private function scanAndRewrite(int $attachmentId, string $url, ?string $newUrl): array
    {
        [$found, $truncated] = $this->scanReferences($attachmentId, $url);
        if ($newUrl === null) {
            return [$found, []];
        }

        [$rewritten, $remaining] = $this->rewriteReferences($found, $url, $newUrl);
        if ($truncated) {
            [$remaining] = $this->scanReferences($attachmentId, $url);
        }

        return [$remaining, $rewritten];
    }

    /**
     * Posts and widgets whose stored data still contains the URL's path.
     *
     * @return array{posts: list<array{id:int,type:string,title:string,status:string,fields:list<string>}>, widgets: list<array{id:int,name:string}>}
     */
    private function findReferences(int $attachmentId, string $url): array
    {
        return $this->scanReferences($attachmentId, $url)[0];
    }

    /**
     * findReferences() plus whether any query hit the row limit.
     *
     * @return array{0: array{posts: list<array>, widgets: list<array>}, 1: bool}
     */
    private function scanReferences(int $attachmentId, string $url): array
    {
        global $wpdb;

        [$plain, $escaped] = self::referencePaths($url);
        $likePlain = '%' . $wpdb->esc_like($plain) . '%';
        $likeEscaped = '%' . $wpdb->esc_like($escaped) . '%';

        $posts = [];
        $contentRows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_type, post_title, post_status FROM {$wpdb->posts}
             WHERE post_type <> 'revision' AND ID <> %d AND post_content LIKE %s
             LIMIT %d",
            $attachmentId,
            $likePlain,
            self::REFERENCE_SCAN_LIMIT
        ));
        foreach ((array) $contentRows as $row) {
            $posts[(int) $row->ID] = [
                'id'     => (int) $row->ID,
                'type'   => (string) $row->post_type,
                'title'  => (string) $row->post_title,
                'status' => (string) $row->post_status,
                'fields' => ['post_content'],
            ];
        }

        $metaRows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_type, p.post_title, p.post_status FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_elementor_data' AND p.post_type <> 'revision'
             AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s)
             LIMIT %d",
            $likePlain,
            $likeEscaped,
            self::REFERENCE_SCAN_LIMIT
        ));
        foreach ((array) $metaRows as $row) {
            $pid = (int) $row->ID;
            if (!isset($posts[$pid])) {
                $posts[$pid] = [
                    'id'     => $pid,
                    'type'   => (string) $row->post_type,
                    'title'  => (string) $row->post_title,
                    'status' => (string) $row->post_status,
                    'fields' => [],
                ];
            }
            $posts[$pid]['fields'][] = '_elementor_data';
        }

        $widgets = [];
        $widgetsTable = \WPOS\Database\Schema::widgetsTable();
        $widgetRows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, name FROM {$widgetsTable}
             WHERE templates LIKE %s OR templates LIKE %s OR config LIKE %s OR config LIKE %s
             LIMIT %d",
            $likePlain,
            $likeEscaped,
            $likePlain,
            $likeEscaped,
            self::REFERENCE_SCAN_LIMIT
        ));
        foreach ((array) $widgetRows as $row) {
            $widgets[] = ['id' => (int) $row->id, 'name' => (string) $row->name];
        }

        $truncated = count((array) $contentRows) >= self::REFERENCE_SCAN_LIMIT
            || count((array) $metaRows) >= self::REFERENCE_SCAN_LIMIT
            || count((array) $widgetRows) >= self::REFERENCE_SCAN_LIMIT;

        return [['posts' => array_values($posts), 'widgets' => $widgets], $truncated];
    }

    /**
     * Repoint post_content and _elementor_data from the old URL to the new one.
     *
     * post_content is written through wp_update_post, _elementor_data through
     * Elementor's Document::save() (saveElementorTree, spec 03 §4.4 rule 1), so
     * revisions and the undo recorder capture the prior value and Elementor's
     * after_save, per-document CSS and element cache follow the change. kses is
     * lifted for the content write only: the change is a URL substring, and
     * running the whole post through kses would strip unrelated markup
     * (iframes, forms, scripts). An Elementor tree that cannot go through
     * Document::save() unchanged is left as it is and reported as still using
     * the old URL, with the reason under `not_rewritten`. That includes a tree
     * Elementor's kses pass would alter: Document::save() runs kses over the
     * whole tree for a user without unfiltered_html (multisite administrators,
     * DISALLOW_UNFILTERED_HTML), which would strip markup from unrelated
     * widgets, so for that user the rewrite is refused instead (spec 09 §3).
     *
     * Takes the scan already made by the caller and returns, next to the
     * writes, what is still left pointing at the old URL: the fields whose
     * write failed, and every widget.
     *
     * @param array{posts: list<array>, widgets: list<array>} $found
     * @return array{0: list<array{id:int,field:string,replacements:int}>, 1: array{posts: list<array>, widgets: list<array>}}
     */
    private function rewriteReferences(array $found, string $previousUrl, string $newUrl): array
    {
        $done = [];
        $left = [];

        foreach ($found['posts'] as $ref) {
            $pid = $ref['id'];
            $failed = [];
            $reasons = [];

            if (in_array('post_content', $ref['fields'], true)) {
                $current = get_post_field('post_content', $pid, 'raw');
                $count = 0;
                $updated = self::replaceUrl((string) $current, $previousUrl, $newUrl, $count);
                if ($count > 0) {
                    $ksesOn = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
                    if ($ksesOn) {
                        kses_remove_filters();
                    }
                    $saved = wp_update_post(wp_slash(['ID' => $pid, 'post_content' => $updated]), true);
                    if ($ksesOn) {
                        kses_init_filters();
                    }
                    if (!is_wp_error($saved) && $saved) {
                        $done[] = ['id' => $pid, 'field' => 'post_content', 'replacements' => $count];
                    } else {
                        $failed[] = 'post_content';
                    }
                }
            }

            if (in_array('_elementor_data', $ref['fields'], true)) {
                $current = get_post_meta($pid, '_elementor_data', true);
                if (is_string($current)) {
                    $count = 0;
                    $updated = self::replaceUrl($current, $previousUrl, $newUrl, $count);
                    if ($count > 0) {
                        $refused = self::saveElementorTree($pid, $updated);
                        if ($refused === null) {
                            $done[] = ['id' => $pid, 'field' => '_elementor_data', 'replacements' => $count];
                        } else {
                            $failed[] = '_elementor_data';
                            $reasons['_elementor_data'] = $refused;
                        }
                    }
                }
            }

            if ($failed !== []) {
                $left[] = array_merge($ref, ['fields' => $failed], $reasons === [] ? [] : ['not_rewritten' => $reasons]);
            }
        }

        return [$done, ['posts' => $left, 'widgets' => $found['widgets']]];
    }

    /**
     * Save a repointed `_elementor_data` JSON string through Elementor's
     * Document::save(), never update_post_meta (spec 03 §4.4 rule 1). Null when
     * saved; otherwise the reason nothing was written: Elementor's document API
     * is not loaded, the JSON is not a tree, the tree holds a node Elementor
     * cannot build (save would silently delete it from the page), Elementor's
     * kses pass would change the tree (the user lacks unfiltered_html and some
     * widget holds markup wp_kses_post strips), or Elementor refuses the save
     * (the current user cannot edit the document: no user on an API-key call).
     */
    private static function saveElementorTree(int $postId, string $json): ?string
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->documents)) {
            return 'Elementor is not active';
        }
        $tree = json_decode($json, true);
        if (!is_array($tree) || ($tree !== [] && !array_is_list($tree))) {
            return 'the stored Elementor data is not an element tree';
        }
        // Documents_Manager::get( $post_id, false ): the post's document, uncached; false when the post
        // has no document type (core/documents-manager.php get, Elementor 2.0-4.3.5).
        $document = \Elementor\Plugin::$instance->documents->get($postId, false);
        if (!is_object($document) || !method_exists($document, 'save')) {
            return 'the post is not an Elementor document';
        }
        // Document::get_elements_raw_data skips every element create_element_instance() cannot build
        // (core/base/document.php, includes/managers/elements.php, Elementor 4.3.5).
        if ((new NodeVersions())->unknownIds($tree) !== []) {
            return 'the page holds an element Elementor cannot load, which saving would remove';
        }
        // Document::save runs `if ( ! current_user_can( 'unfiltered_html' ) ) $data = Utils::kses_post_deep( $data );`
        // over the whole save data, elements included (core/base/document.php:856-858, Elementor 4.3.5;
        // Utils::kses_post_deep is map_deep + wp_kses_post on every string, includes/utils.php:926-930).
        // A URL rewrite must not strip markup from unrelated widgets, so refuse when that pass would change the tree.
        if (!current_user_can('unfiltered_html') && self::ksesPostDeep($tree) !== $tree) {
            return 'saving as a user without unfiltered_html would let Elementor strip markup (scripts, iframes, forms) '
                . 'from other widgets on the page; repoint it as a user who has unfiltered_html, or by hand';
        }

        try {
            // Document::save( [ 'elements' => … ] ): false when !is_editable_by_current_user(); else
            // save_elements (update_metadata, elementor/db/before_save -> revision), Post_CSS delete,
            // delete_cache (_elementor_element_cache), elementor/document/after_save
            // (core/base/document.php save, Elementor 2.5-4.3.5).
            return $document->save(['elements' => $tree]) !== false
                ? null
                : 'the current user cannot edit the page in Elementor';
        } catch (\Throwable $e) {
            // get_elements_raw_data throws on a non-array element (core/base/document.php, Elementor 4.3.5).
            return 'Elementor could not save the page';
        }
    }

    /**
     * Elementor's own kses pass, Utils::kses_post_deep (includes/utils.php:926-930, Elementor 4.3.5),
     * with the same map_deep + wp_kses_post fallback when that method is missing.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function ksesPostDeep(array $data): array
    {
        if (method_exists('\Elementor\Utils', 'kses_post_deep')) {
            return (array) \Elementor\Utils::kses_post_deep($data);
        }

        return (array) map_deep($data, static function ($value) {
            return is_string($value) ? wp_kses_post($value) : $value;
        });
    }

    /**
     * The two forms a stored URL takes: its path as written in HTML and block
     * attributes, and the same path JSON-escaped (`\/`) as Elementor stores it.
     * Matching on the path, not the full URL, also catches http/https and
     * root-relative variants of the same upload.
     *
     * @return array{0:string,1:string}
     */
    public static function referencePaths(string $url): array
    {
        $path = wp_parse_url($url, PHP_URL_PATH);
        $plain = is_string($path) && $path !== '' ? $path : $url;

        return [$plain, str_replace('/', '\\/', $plain)];
    }

    /**
     * Replace the old URL's path with the new one in both forms. Sized variants
     * (`name-1024x683.jpg`) are left alone: they still exist on disk.
     */
    public static function replaceUrl(string $text, string $oldUrl, string $newUrl, ?int &$count = null): string
    {
        [$oldPlain, $oldEscaped] = self::referencePaths($oldUrl);
        [$newPlain, $newEscaped] = self::referencePaths($newUrl);

        $count = 0;
        if ($oldPlain === '' || $oldPlain === $newPlain) {
            return $text;
        }

        return str_replace([$oldPlain, $oldEscaped], [$newPlain, $newEscaped], $text, $count);
    }

    /**
     * POST /v2/images/{id}/restore — Restore from backup.
     *
     * Body: { rewrite_references (bool, default: true when the conversion
     * rewrote references) }
     *
     * The optimized file the attachment pointed at is only deleted when the
     * reference scan finds nothing still using its URL. After a conversion with
     * rewrite_references, content points at the converted URL, so the restore
     * rewrites those references back to the restored URL first; whatever still
     * uses the converted URL afterwards (widgets, a failed write) keeps that
     * file on disk, recorded in _wpos_kept_files.
     */
    public function restoreOriginal(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment') {
            return new \WP_REST_Response(['error' => 'Attachment not found'], 404);
        }

        $backupFilename = get_post_meta($id, '_wpos_original_backup', true);
        if (empty($backupFilename)) {
            return new \WP_REST_Response(['error' => 'No backup found for this image'], 404);
        }

        $currentPath = get_attached_file($id);
        $dir = dirname($currentPath);
        $backupPath = $dir . '/' . $backupFilename;

        if (!file_exists($backupPath)) {
            return new \WP_REST_Response(['error' => 'Backup file not found on disk'], 404);
        }

        $rewriteParam = $request->get_param('rewrite_references');
        $rewriteBack = $rewriteParam === null
            ? get_post_meta($id, '_wpos_references_rewritten', true) === '1'
            : rest_sanitize_boolean($rewriteParam);

        $currentUrl = (string) wp_get_attachment_url($id);
        $filesBefore = $this->attachmentFiles($id);

        // Get original format from metadata
        $originalFormat = get_post_meta($id, '_wpos_original_format', true);

        // Restore: copy backup over current file
        $originalExtension = pathinfo($backupFilename, PATHINFO_EXTENSION);
        $baseName = pathinfo($backupFilename, PATHINFO_FILENAME);
        // Remove the '-original' suffix to get the real original name
        $restoredBaseName = preg_replace('/-original$/', '', $baseName);
        $restoredPath = $dir . '/' . $restoredBaseName . '.' . $originalExtension;

        if (!copy($backupPath, $restoredPath)) {
            return new \WP_REST_Response(['error' => 'Failed to restore from backup'], 500);
        }

        // Remove backup file
        wp_delete_file($backupPath);

        // Update attachment
        update_attached_file($id, $restoredPath);

        if ($originalFormat) {
            wp_update_post([
                'ID'             => $id,
                'post_mime_type' => $originalFormat,
            ]);
        }

        // Regenerate thumbnails (requires admin image functions in REST context)
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $metadata = wp_generate_attachment_metadata($id, $restoredPath);
        wp_update_attachment_metadata($id, $metadata);

        $response = [
            'success' => true,
            'id'      => $id,
            'message' => 'Image restored to original',
        ];

        // The optimized file had its own URL: only delete it once nothing found
        // still uses it, rewriting references back first when asked (PG-061).
        if ($currentPath !== $restoredPath && file_exists($currentPath)) {
            $restoredUrl = (string) wp_get_attachment_url($id);
            $response['previous_url'] = $currentUrl;
            $response['url'] = $restoredUrl;

            if ($currentUrl === '') {
                $remaining = ['posts' => [], 'widgets' => []];
            } else {
                [$remaining, $rewritten] = $this->scanAndRewrite($id, $currentUrl, $rewriteBack && $restoredUrl !== '' ? $restoredUrl : null);
                if ($rewriteBack) {
                    $response['references_rewritten'] = $rewritten;
                }
            }
            $response['references'] = $remaining;

            $remainingCount = count($remaining['posts']) + count($remaining['widgets']);
            $currentKept = $remainingCount > 0 || !\WPOS\Support\Files::delete($currentPath);
            $response['optimized_file_kept'] = $currentKept;
            if ($currentKept) {
                $response['optimized_file_kept_reason'] = $remainingCount > 0
                    ? 'kept: ' . $remainingCount . ' reference(s) still use the optimized URL (see references)'
                    : 'kept: the optimized file could not be removed';
            }
        }

        $this->trackKeptFiles($id, $filesBefore);

        // Clear optimization metadata
        delete_post_meta($id, '_wpos_optimized');
        delete_post_meta($id, '_wpos_original_size');
        delete_post_meta($id, '_wpos_optimized_size');
        delete_post_meta($id, '_wpos_original_format');
        delete_post_meta($id, '_wpos_optimized_format');
        delete_post_meta($id, '_wpos_optimized_at');
        delete_post_meta($id, '_wpos_original_backup');
        delete_post_meta($id, '_wpos_references_rewritten');

        return new \WP_REST_Response($response, 200);
    }

    /**
     * Hooks that must run outside REST requests: media deletion happens from
     * wp-admin, WP-CLI and other plugins too.
     */
    public static function registerCleanupHooks(): void
    {
        add_action('delete_attachment', [self::class, 'deleteKeptFiles'], 10, 1);
    }

    /**
     * delete_attachment: remove the files this plugin left beside the
     * attachment that WordPress does not know about: the old-format files kept
     * by a conversion (and their sub-sizes) and the -original backup.
     */
    public static function deleteKeptFiles($postId): void
    {
        $postId = (int) $postId;
        $file = get_attached_file($postId);
        if (!$file) {
            return;
        }
        $dir = dirname($file);

        $names = (array) get_post_meta($postId, '_wpos_kept_files', true);
        $backup = get_post_meta($postId, '_wpos_original_backup', true);
        if (is_string($backup) && $backup !== '') {
            $names[] = $backup;
        }

        // WordPress deletes the files in the attachment's own metadata itself.
        $own = self::currentFiles($postId);
        foreach (array_unique($names) as $name) {
            $name = is_string($name) ? basename($name) : '';
            if ($name === '' || in_array($name, $own, true)) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                wp_delete_file($path);
            }
        }
    }

    /** Basenames of the attachment's current full-size file and sub-sizes. */
    private function attachmentFiles(int $id): array
    {
        return self::currentFiles($id);
    }

    private static function currentFiles(int $id): array
    {
        $files = [];
        $file = get_attached_file($id);
        if ($file) {
            $files[] = basename($file);
        }
        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta)) {
            if (!empty($meta['original_image'])) {
                $files[] = basename((string) $meta['original_image']);
            }
            foreach ((array) ($meta['sizes'] ?? []) as $size) {
                if (!empty($size['file'])) {
                    $files[] = basename((string) $size['file']);
                }
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Record the files that were part of the attachment before this change,
     * are no longer in its metadata, and are still on disk, so
     * deleteKeptFiles() can remove them with the attachment.
     */
    private function trackKeptFiles(int $id, array $filesBefore): void
    {
        $dir = dirname((string) get_attached_file($id));
        $stored = get_post_meta($id, '_wpos_kept_files', true);
        $current = self::currentFiles($id);

        $kept = [];
        foreach (array_merge(is_array($stored) ? $stored : [], $filesBefore) as $name) {
            $name = basename((string) $name);
            if ($name !== '' && !in_array($name, $current, true) && is_file($dir . '/' . $name)) {
                $kept[] = $name;
            }
        }
        $kept = array_values(array_unique($kept));

        if ($kept === []) {
            delete_post_meta($id, '_wpos_kept_files');
        } else {
            update_post_meta($id, '_wpos_kept_files', $kept);
        }
    }

    /**
     * GET /v2/images/stats — Aggregate optimization stats.
     */
    public function getStats(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        // Total images
        $totalImages = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts}
                 WHERE post_type = 'attachment'
                 AND post_mime_type LIKE %s
                 AND post_status = 'inherit'",
                'image/%'
            )
        );

        // Optimized count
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

        // Total bytes saved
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

        return new \WP_REST_Response([
            'total_images'     => $totalImages,
            'optimized_count'  => $optimizedCount,
            'unoptimized_count' => $totalImages - $optimizedCount,
            'original_bytes'   => $originalTotal,
            'optimized_bytes'  => $optimizedTotal,
            'bytes_saved'      => $bytesSaved,
            'savings_percent'  => $savingsPercent,
        ], 200);
    }

    /**
     * Format image data for API response.
     */
    private function formatImageData(\WP_Post $post): array
    {
        $filePath = get_attached_file($post->ID);
        $fileSize = $filePath && file_exists($filePath) ? filesize($filePath) : 0;
        $isOptimized = get_post_meta($post->ID, '_wpos_optimized', true) === '1';

        $data = [
            'id'        => $post->ID,
            'title'     => $post->post_title,
            'filename'  => basename($filePath ?: ''),
            'mime_type' => $post->post_mime_type,
            'url'       => wp_get_attachment_url($post->ID),
            'file_size' => $fileSize,
            'date'      => $post->post_date_gmt,
            'optimized' => $isOptimized,
        ];

        if ($isOptimized) {
            $data['optimization'] = [
                'original_size'    => (int) get_post_meta($post->ID, '_wpos_original_size', true),
                'optimized_size'   => (int) get_post_meta($post->ID, '_wpos_optimized_size', true),
                'original_format'  => get_post_meta($post->ID, '_wpos_original_format', true),
                'optimized_format' => get_post_meta($post->ID, '_wpos_optimized_format', true),
                'optimized_at'     => get_post_meta($post->ID, '_wpos_optimized_at', true),
                'has_backup'       => !empty(get_post_meta($post->ID, '_wpos_original_backup', true)),
            ];

            $origSize = $data['optimization']['original_size'];
            $optSize = $data['optimization']['optimized_size'];
            $data['optimization']['savings_bytes'] = max(0, $origSize - $optSize);
            $data['optimization']['savings_percent'] = $origSize > 0
                ? round((($origSize - $optSize) / $origSize) * 100, 1)
                : 0;
        }

        // Image dimensions
        $metadata = wp_get_attachment_metadata($post->ID);
        if ($metadata && isset($metadata['width'])) {
            $data['width'] = (int) $metadata['width'];
            $data['height'] = (int) $metadata['height'];
        }

        return $data;
    }

    /**
     * Convert MIME type to file extension.
     */
    private function mimeToExtension(string $mimeType): string
    {
        $map = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
        ];

        return $map[$mimeType] ?? 'jpg';
    }
}
