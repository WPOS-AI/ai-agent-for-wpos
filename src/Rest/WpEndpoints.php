<?php
/**
 * WordPress REST Endpoints (Thin API)
 *
 * Provides minimal CRUD operations for pages, posts, Elementor elements, and CPT templates.
 * Business logic and validation are handled by the backend MCP server.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Content\BlockMarkup;
use WPOS\Elementor\PageHelper;
use WPOS\Rest\ActionCapabilities;
use WPOS\Security\ChatAttachmentPrivacy;
use WPOS\Security\MetaKeyGuard;
use WPOS\WpMcp\CptTargets;
use WPOS\WpMcp\CptTemplateTools;

/**
 * Thin REST API for WordPress operations
 */
class WpEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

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
     * Register all routes.
     */
    public function registerRoutes(): void
    {
        // Expose the source-zip tag on attachments through core wp/v2/media so
        // the Files panel can group a zip's uploaded media under one folder.
        // Registered here (rest_api_init) before any /media response is built.
        register_post_meta('attachment', 'wpos_source_zip', [
            'type'         => 'string',
            'single'       => true,
            'show_in_rest' => true,
            'auth_callback' => function () { return current_user_can('upload_files'); },
        ]);

        // When a font's media attachment is deleted (Files panel delete goes
        // through core DELETE /wp/v2/media, which fires this), remove the
        // Fonts-Library face(s) we registered for it so no orphaned family is
        // left pointing at a dead URL. Registered here so it's active for the
        // REST delete request that triggers it.
        if (!has_action('delete_attachment', [$this, 'cleanupFontFacesOnAttachmentDelete'])) {
            add_action('delete_attachment', [$this, 'cleanupFontFacesOnAttachmentDelete']);
        }

        // Core /wp/v2 post writes reached through the site MCP (wp_api_write,
        // wp_rest_call) get the same block-attribute encoding as this plugin's
        // own content routes, so kses cannot escape their delimiters (PG-056).
        BlockMarkup::registerRestInsertFilters();

        // ========================================
        // Page Routes
        // ========================================
        register_rest_route(self::NAMESPACE, '/pages', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listPages'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createPage'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forFixedTypeCreate('page', 'draft'),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/pages/search', [
            'methods' => 'GET',
            'callback' => [$this, 'findPages'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/pages/templates', [
            'methods' => 'GET',
            'callback' => [$this, 'getPageTemplates'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/pages/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPage'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updatePage'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'id', true),
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deletePage'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('delete_post', 'delete'),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/pages/(?P<id>\d+)/duplicate', [
            'methods' => 'POST',
            'callback' => [$this, 'duplicatePage'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'duplicate', 'id', true),
        ]);

        register_rest_route(self::NAMESPACE, '/pages/(?P<id>\d+)/convert-to-elementor', [
            'methods' => 'POST',
            'callback' => [$this, 'convertToElementor'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // ========================================
        // Elementor Element Routes
        // ========================================
        register_rest_route(self::NAMESPACE, '/elementor/(?P<page_id>\d+)/elements', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPageElements'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'addElement'],
                'permission_callback' => [$this, 'checkPermission'],
                'args' => [
                    'convert' => [
                        'type' => 'boolean',
                        'required' => false,
                        'description' => 'Convert a page that has WordPress-editor content or an earlier Elementor layout to Elementor (its content is carried over). Without it such a page is refused with 409.',
                    ],
                ],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'page_id'),
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'clearPageElements'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'page_id'),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/elementor/(?P<page_id>\d+)/elements/(?P<element_id>[a-f0-9]+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'removeElement'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'page_id'),
        ]);

        // ========================================
        // Post Routes (any post type)
        // ========================================
        register_rest_route(self::NAMESPACE, '/posts', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'listPosts'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'createPost'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forDynamicTypeCreate('post_type', 'post', 'publish'),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/posts/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPost'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updatePost'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'id', true),
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deletePost'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('delete_post', 'delete'),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/posts/(?P<id>\d+)/duplicate', [
            'methods' => 'POST',
            'callback' => [$this, 'duplicatePost'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'duplicate', 'id', true),
        ]);

        // PG-096: a short-lived, single-use link that renders an unpublished
        // post (or one of its revisions) to an anonymous browser exactly as a
        // visitor will see it. Same capability core asks for to preview: edit_post.
        register_rest_route(self::NAMESPACE, '/posts/(?P<id>\d+)/preview-link', [
            'methods' => 'POST',
            'callback' => [$this, 'createPreviewLink'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'preview'),
        ]);

        register_rest_route(self::NAMESPACE, '/post-types', [
            'methods' => 'GET',
            'callback' => [$this, 'getPostTypes'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/media/upload', [
            'methods' => 'POST',
            'callback' => [$this, 'uploadMedia'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::fixed('upload_files', 'upload media'),
        ]);

        register_rest_route(self::NAMESPACE, '/media/upload-base64', [
            'methods' => 'POST',
            'callback' => [$this, 'uploadMediaBase64'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::fixed('upload_files', 'upload media'),
        ]);

        // ========================================
        // Media Library Routes
        // ========================================
        register_rest_route(self::NAMESPACE, '/media', [
            'methods' => 'GET',
            'callback' => [$this, 'listMedia'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Look up an existing attachment by content hash (sha256) — used by the
        // backend to skip re-uploading a media file that's already in the
        // library, no matter what name it's re-uploaded under.
        register_rest_route(self::NAMESPACE, '/media/find-by-hash', [
            'methods' => 'GET',
            'callback' => [$this, 'findMediaByHash'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Fonts Library — uploaded fonts live here (not the Media Library).
        register_rest_route(self::NAMESPACE, '/fonts', [
            'methods' => 'GET',
            'callback' => [$this, 'listFonts'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
        register_rest_route(self::NAMESPACE, '/fonts/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'deleteFont'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/media/(?P<id>\d+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getMedia'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'updateMedia'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit'),
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deleteMedia'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('delete_post', 'delete'),
            ],
        ]);

        // ========================================
        // CPT Template Routes
        // ========================================
        register_rest_route(self::NAMESPACE, '/cpt-templates', [
            'methods' => 'GET',
            'callback' => [$this, 'getAllCptTemplates'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getCptTemplate'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'removeCptTemplate'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/single', [
            'methods' => 'POST',
            'callback' => [$this, 'setCptSingleTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/archive', [
            'methods' => 'POST',
            'callback' => [$this, 'setCptArchiveTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/create-single', [
            'methods' => 'POST',
            'callback' => [$this, 'createCptSingleTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/create-archive', [
            'methods' => 'POST',
            'callback' => [$this, 'createCptArchiveTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Header/Footer template endpoints
        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/header', [
            'methods' => 'POST',
            'callback' => [$this, 'setCptHeaderTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/footer', [
            'methods' => 'POST',
            'callback' => [$this, 'setCptFooterTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/create-header', [
            'methods' => 'POST',
            'callback' => [$this, 'createCptHeaderTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/create-footer', [
            'methods' => 'POST',
            'callback' => [$this, 'createCptFooterTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/(?P<post_type>[a-z0-9_-]+)/remove-header-footer', [
            'methods' => 'POST',
            'callback' => [$this, 'removeCptHeaderFooterTemplate'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-templates/preview-post', [
            'methods' => 'POST',
            'callback' => [$this, 'setCptPreviewPost'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/cpt-post-types', [
            'methods' => 'GET',
            'callback' => [$this, 'listCptPostTypes'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Site-wide Header/Footer endpoints
        register_rest_route(self::NAMESPACE, '/site-header-footer', [
            'methods' => 'GET',
            'callback' => [$this, 'getSiteHeaderFooter'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-header', [
            'methods' => 'POST',
            'callback' => [$this, 'setSiteHeader'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-footer', [
            'methods' => 'POST',
            'callback' => [$this, 'setSiteFooter'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-header/create', [
            'methods' => 'POST',
            'callback' => [$this, 'createSiteHeader'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-footer/create', [
            'methods' => 'POST',
            'callback' => [$this, 'createSiteFooter'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-header/remove', [
            'methods' => 'POST',
            'callback' => [$this, 'removeSiteHeader'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-footer/remove', [
            'methods' => 'POST',
            'callback' => [$this, 'removeSiteFooter'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Update header/footer conditions
        register_rest_route(self::NAMESPACE, '/site-header/conditions', [
            'methods' => 'POST',
            'callback' => [$this, 'updateSiteHeaderConditions'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/site-footer/conditions', [
            'methods' => 'POST',
            'callback' => [$this, 'updateSiteFooterConditions'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // Site 404 page (PG-036)
        register_rest_route(self::NAMESPACE, '/site-404', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSite404Page'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'setSite404Page'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/site-404/clear', [
            'methods' => 'POST',
            'callback' => [$this, 'clearSite404Page'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        // ========================================
        // Host page cache / CDN (PG-059)
        // ========================================
        register_rest_route(self::NAMESPACE, '/cache', [
            'methods' => 'GET',
            'callback' => [$this, 'getPageCacheStatus'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::fixed('edit_posts', 'see the page cache'),
        ]);

        register_rest_route(self::NAMESPACE, '/cache/purge', [
            'methods' => 'POST',
            'callback' => [$this, 'purgePageCache'],
            'permission_callback' => [$this, 'checkPermission'],
            // Purging everything (and the CDN) is site-wide and can cost money:
            // administrators only (manage_options). Purging some pages needs edit_post on each.
            ActionCapabilities::ATTR => static function (\WP_REST_Request $request): array {
                $ids = $request->get_param('post_ids');
                $ids = is_array($ids) ? array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)) : [];
                $scope = (string) ($request->get_param('scope') ?: ($ids ? 'posts' : 'all'));
                if ($scope !== 'posts') {
                    return ['checks' => [['cap' => 'manage_options', 'label' => 'purge the whole page cache']]];
                }
                $checks = [['cap' => 'edit_posts', 'label' => 'purge the page cache']];
                foreach (array_slice($ids, 0, 200) as $id) {
                    if (get_post($id)) {
                        $checks[] = ['cap' => 'edit_post', 'args' => [$id], 'label' => 'purge the cache of a page you cannot edit'];
                    }
                }
                return ['checks' => $checks];
            },
            'args' => [
                'scope' => ['type' => 'string', 'enum' => ['all', 'posts']],
                'post_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ]);

        // ========================================
        // Gutenberg Block Routes
        // ========================================
        register_rest_route(self::NAMESPACE, '/gutenberg/block-types', [
            'methods' => 'GET',
            'callback' => [$this, 'getGutenbergBlockTypes'],
            'permission_callback' => [$this, 'checkPermission'],
            // EWB #668: the merged schema (server registry, block.json/JS scan, editor snapshot) is paged.
            'args' => [
                'category' => ['type' => 'string'],
                'search' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'include_children' => ['type' => 'boolean'],
                'detail' => ['type' => 'string', 'enum' => ['summary', 'full']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => \WPOS\Gutenberg\BlockSchema::MAX_LIMIT],
                'offset' => ['type' => 'integer', 'minimum' => 0],
            ],
        ]);

        // EWB #668 passive capture: the block editor posts wp.blocks.getBlockTypes() here (cookie + X-WP-Nonce)
        // for administrators while the stored snapshot is missing or stale (Gutenberg\BlockSchemaCapture).
        register_rest_route(self::NAMESPACE, '/gutenberg/block-schema/capture', [
            'methods' => 'POST',
            'callback' => [$this, 'captureBlockSchema'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::fixed('manage_options', 'record the block editor schema'),
        ]);

        // EWB #668: lints plus the editor's verdict when one is available. Reads only; a dry run (blocks or
        // content) needs edit_posts, a stored post needs edit_post on it.
        register_rest_route(self::NAMESPACE, '/gutenberg/validate', [
            'methods' => 'POST',
            'callback' => [$this, 'validateGutenbergBlocks'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => static function (\WP_REST_Request $request): array {
                $id = (int) $request->get_param('id');
                if ($id > 0) {
                    return get_post($id)
                        ? ['checks' => [['cap' => 'edit_post', 'args' => [$id], 'label' => 'check the blocks of a post you cannot edit']]]
                        : ['checks' => []];
                }
                return ['checks' => [['cap' => 'edit_posts', 'label' => 'check blocks']]];
            },
            'args' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                'post_type' => ['type' => 'string'],
                'blocks' => ['type' => 'array'],
                'content' => ['type' => 'string'],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/gutenberg/(?:pages|posts)/(?P<id>\d+)/blocks', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPageBlocks'],
                'permission_callback' => [$this, 'checkPermission'],
                // The block tree is an editing surface: read needs edit_post, not
                // read_post (which for a published post is plain `read` and would
                // expose password-protected and members-only content to subscribers).
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'read', 'id', false, 'edit_posts', true),
            ],
            [
                'methods' => 'PUT',
                'callback' => [$this, 'setPageBlocks'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'id', false, 'edit_posts', true),
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'addPageBlock'],
                'permission_callback' => [$this, 'checkPermission'],
                ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'id', false, 'edit_posts', true),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/gutenberg/(?:pages|posts)/(?P<id>\d+)/blocks/(?P<index>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'removePageBlock'],
            'permission_callback' => [$this, 'checkPermission'],
            ActionCapabilities::ATTR => ActionCapabilities::forExistingContent('edit_post', 'edit', 'id', false, 'edit_posts', true),
        ]);
    }

    /**
     * Check if the request is authorized.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        $method = $request->get_method();
        $route = $request->get_route();

        // FEATURE-GATING: Allow GET (reading pages/posts) - viewing existing content
        // CREATE/UPDATE/DELETE + AI routes require license
        if ($method !== 'GET' || $this->isAIRoute($route)) {
            // SECURITY: AI-powered content operations require valid license
            if (!Security::hasValidLicense()) {
                return new \WP_Error(
                    'license_required_ai',
                    'AI-powered content operations require a valid license.',
                    ['status' => 402]
                );
            }

            // SECURITY: Verify domain lock
            $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent('domain_lock_blocked_wp_operation', [
                    'code' => $domainCheck['code'],
                    'ip' => Security::getClientIp(),
                    'method' => $method,
                    'route' => $route,
                ]);

                return new \WP_Error(
                    'domain_lock_failed',
                    $domainCheck['message'],
                    ['status' => 403]
                );
            }
        }

        // Check for WordPress nonce (admin UI requests) — a real logged-in
        // WordPress user is behind this request, so check the specific
        // capability the route declares (e.g. publish_pages) rather than
        // requiring manage_options for every action.
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest') && is_user_logged_in()) {
            // The real user is the actor; X-WPCursor-Acting-User-Id is ignored
            // on this path (it is only meaningful behind a verified MCP key).
            $this->recordActor($request, wp_get_current_user());
            $capabilityCheck = ActionCapabilities::authorize($request);
            if ($capabilityCheck === true) {
                return true;
            }
            if (is_wp_error($capabilityCheck)) {
                return $capabilityCheck;
            }

            // No per-action capability declared for this route — fall back
            // to the original manage_options-only gate.
            if (current_user_can('manage_options')) {
                return true;
            }
        }

        // Check for API key (MCP server requests). This authenticates the
        // *site connection*, not a specific WordPress user — but the chat
        // agent tells us, via X-WPCursor-Acting-User-Id, which WordPress user
        // is actually behind this call when it knows (an assigned workspace
        // member, not the account owner). Resolve and enforce that user's
        // capability for the action; no header at all keeps the original
        // fully-trusted behavior. See ActionCapabilities' class docblock.
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                // The backend only ever SENDS this header for a member's own
                // call (never the owner's) — so a present-but-unresolvable
                // value (a deleted WP account, a stale id, a bad value) is
                // still a member's call, not an anonymous/trusted one, and
                // must not fall back to full trust. Only a genuinely ABSENT
                // header — an older backend, or a session with nothing to
                // resolve — keeps the legacy fully-trusted behavior.
                $this->recordActor($request, null);
                $actingUserHeader = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
                if (!empty($actingUserHeader)) {
                    $actingUser = $this->resolveActingUser($request);
                    if ($actingUser === null) {
                        return new \WP_Error(
                            \WPOS\Core\LegacyProtocol::ERR_CAPABILITY_DENIED,
                            __(
                                "We couldn't verify your WordPress account for this action. Please sign out and back in, or contact your admin if this continues.",
                                'ai-agent-for-wpos'
                            ),
                            ['status' => 403]
                        );
                    }

                    $capabilityCheck = ActionCapabilities::authorize($request, $actingUser);
                    if (is_wp_error($capabilityCheck)) {
                        return $capabilityCheck;
                    }
                    $this->recordActor($request, $actingUser);
                }

                return true;
            }
        }

        // Check for signed request token
        $requestToken = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN);
        if (!empty($requestToken)) {
            return $this->verifyRequestToken($requestToken);
        }

        // Allow logged-in admin users even without nonce (for direct REST calls)
        if (is_user_logged_in()) {
            $this->recordActor($request, wp_get_current_user());
            $capabilityCheck = ActionCapabilities::authorize($request);
            if ($capabilityCheck === true) {
                return true;
            }
            if (is_wp_error($capabilityCheck)) {
                return $capabilityCheck;
            }

            if (current_user_can('manage_options')) {
                return true;
            }
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    /** Request attribute holding the actor checkPermission verified (WP_User|null). */
    private const ACTOR_ATTR = '_wpos_verified_actor';

    /**
     * Record who is verifiably behind this request. Set only by checkPermission
     * (cookie+nonce: the logged-in user; valid MCP key: the resolved acting
     * user, or null for the key's own session; request token: null). Handlers
     * read this, never the raw headers.
     */
    private function recordActor(\WP_REST_Request $request, ?\WP_User $actor): void
    {
        $request->set_attributes(array_merge($request->get_attributes(), [self::ACTOR_ATTR => $actor]));
    }

    /**
     * Resolve the WordPress user behind an X-MCP-API-Key call from the
     * X-WPCursor-Acting-User-Id header. Only call this after the key has been
     * verified with hash_equals. Returns null for a missing, malformed or
     * unknown id; checkPermission turns that into a 403 for a key call.
     */
    private function resolveActingUser(\WP_REST_Request $request): ?\WP_User
    {
        $header = $request->get_header(\WPOS\Core\LegacyProtocol::HEADER_ACTING_USER_ID);
        if (empty($header) || !ctype_digit((string) $header)) {
            return null;
        }

        $user = get_userdata((int) $header);

        return $user instanceof \WP_User ? $user : null;
    }

    /**
     * Insert the duplicate. The slash keeps backslashes in copied block
     * comments; kses is detached only when the verified actor (see
     * recordActor) may write unfiltered HTML, so a caller-supplied new_title
     * cannot smuggle markup past kses. A key call with no acting user, and
     * anything unverified, is filtered as WordPress would, like create/update.
     *
     * @return int|\WP_Error
     */
    private function insertDuplicate(\WP_REST_Request $request, array $postData)
    {
        $insert = fn() => wp_insert_post(wp_slash($postData), true);
        $actor = $request->get_attributes()[self::ACTOR_ATTR] ?? null;
        if (\WPOS\Content\PostCopy::mayBypassKses($actor instanceof \WP_User ? $actor : null)) {
            return \WPOS\BuilderBridge\Bridge\DuplicateManager::withoutKses($insert);
        }

        return $insert();
    }

    /**
     * Check if a route uses AI features (requires license even for GET).
     */
    private function isAIRoute(string $route): bool
    {
        // Routes that use AI even for GET requests
        return strpos($route, '/elementor/') !== false ||
               strpos($route, '/cpt-templates/') !== false;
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
    // Page Operations
    // ========================================

    /**
     * List pages.
     */
    public function listPages(\WP_REST_Request $request): \WP_REST_Response
    {
        $status = $request->get_param('status');
        $search = $request->get_param('search');
        $per_page = (int) ($request->get_param('per_page') ?? 20);
        $page = (int) ($request->get_param('page') ?? 1);
        $orderby = $request->get_param('orderby') ?? 'date';
        $order = $request->get_param('order') ?? 'DESC';
        $elementor_only = $request->get_param('elementor_only') === 'true';

        $per_page = min(100, max(1, $per_page));
        $page = max(1, $page);

        $args = [
            'post_type' => 'page',
            'posts_per_page' => $per_page,
            'paged' => $page,
            'orderby' => $orderby,
            'order' => strtoupper($order),
        ];

        if ($status) {
            $args['post_status'] = $status;
        } else {
            $args['post_status'] = ['publish', 'draft', 'private', 'pending'];
        }

        if ($search) {
            $args['s'] = $search;
        }

        if ($elementor_only) {
            $args['meta_query'] = [
                [
                    'key' => '_elementor_edit_mode',
                    'value' => 'builder',
                    'compare' => '=',
                ],
            ];
        }

        $query = new \WP_Query($args);
        $items = [];

        foreach ($query->posts as $post) {
            $is_elementor = get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder';
            $items[] = [
                'id' => $post->ID,
                'title' => $post->post_title,
                'slug' => $post->post_name,
                'status' => $post->post_status,
                'url' => get_permalink($post->ID),
                'edit_url' => get_edit_post_link($post->ID, 'raw'),
                'elementor_edit_url' => $is_elementor ? admin_url('post.php?post=' . $post->ID . '&action=elementor') : null,
                'is_elementor' => $is_elementor,
                'template' => get_page_template_slug($post->ID) ?: 'default',
                'parent' => $post->post_parent,
                'menu_order' => $post->menu_order,
                'date' => $post->post_date,
                'modified' => $post->post_modified,
            ];
        }

        return new \WP_REST_Response([
            'items' => $items,
            'total' => $query->found_posts,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => $query->max_num_pages,
        ]);
    }

    /**
     * Get a single page.
     */
    public function getPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$id} not found."], 404);
        }

        $is_elementor = get_post_meta($id, '_elementor_edit_mode', true) === 'builder';
        $elementor_data = null;

        if ($is_elementor) {
            $data = get_post_meta($id, '_elementor_data', true);
            if ($data) {
                $elementor_data = json_decode($data, true);
            }
        }

        return new \WP_REST_Response([
            'id' => $post->ID,
            'title' => $post->post_title,
            'slug' => $post->post_name,
            'content' => $post->post_content,
            'excerpt' => $post->post_excerpt,
            'status' => $post->post_status,
            'url' => get_permalink($post->ID),
            'edit_url' => get_edit_post_link($post->ID, 'raw'),
            'is_elementor' => $is_elementor,
            'elementor_edit_url' => $is_elementor ? admin_url('post.php?post=' . $id . '&action=elementor') : null,
            'elementor_element_count' => $elementor_data ? count($elementor_data) : 0,
            'template' => get_page_template_slug($id) ?: 'default',
            'parent' => $post->post_parent,
            'parent_title' => $post->post_parent ? get_the_title($post->post_parent) : null,
            'menu_order' => $post->menu_order,
            'author' => $post->post_author,
            'author_name' => get_the_author_meta('display_name', $post->post_author),
            'featured_image' => get_post_thumbnail_id($id) ? wp_get_attachment_url(get_post_thumbnail_id($id)) : null,
            'date' => $post->post_date,
            'modified' => $post->post_modified,
        ]);
    }

    /**
     * Create a page.
     */
    public function createPage(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['title'])) {
            return new \WP_REST_Response(['error' => 'Title is required'], 400);
        }

        // An "Elementor page" on a site without Elementor renders as an empty
        // page: refuse before anything is created.
        if (!empty($body['elementor']) && !PageHelper::isElementorActive()) {
            return $this->errorResponse(PageHelper::inactiveError());
        }

        $elementor = !empty($body['elementor']);
        $status = (string) ($body['status'] ?? 'draft');
        // An Elementor page asked to be published or private is inserted as a
        // draft, converted while it is one (so the engine saves the main post,
        // not a draft of it), then moved to its status, as el_create does
        // (ElementorEngine\Ops\Create steps 4-6).
        $deferStatus = $elementor && in_array($status, \WPOS\ElementorEngine\Document\DocumentResolver::DRAFT_STATUSES, true);

        $post_data = [
            'post_type' => 'page',
            'post_title' => sanitize_text_field($body['title']),
            // Core-encode block attributes or kses escapes the delimiters (PG-056).
            'post_content' => BlockMarkup::normalise($body['content'] ?? ''),
            'post_status' => $deferStatus ? 'draft' : $status,
            'menu_order' => (int) ($body['menu_order'] ?? 0),
        ];

        if (!empty($body['parent'])) {
            $parent = get_post($body['parent']);
            if (!$parent || $parent->post_type !== 'page') {
                return new \WP_REST_Response(['error' => "Parent page with ID {$body['parent']} not found."], 404);
            }
            $post_data['post_parent'] = $body['parent'];
        }

        // wp_slash(): wp_insert_post() unslashes its input, which ate backslashes in content.
        $page_id = wp_insert_post(wp_slash($post_data), true);

        if (is_wp_error($page_id)) {
            return new \WP_REST_Response(['error' => $page_id->get_error_message()], 500);
        }

        // Set template
        if (!empty($body['template'])) {
            update_post_meta($page_id, '_wp_page_template', $body['template']);
        }

        // Initialize as Elementor through the engine (el_apply convert): any
        // content given is carried over as a text-editor widget rather than
        // hidden behind an empty layout. A refusal deletes the new page, so a
        // failed call leaves nothing behind.
        $engine = null;
        if ($elementor) {
            $engine = PageHelper::asUser($this->engineUserId($request), function () use ($page_id, $deferStatus, $status) {
                $converted = PageHelper::convertPage((int) $page_id);
                if (is_wp_error($converted)) {
                    return $converted;
                }
                if ($deferStatus) {
                    $updated = wp_update_post(['ID' => (int) $page_id, 'post_status' => $status], true);
                    if (is_wp_error($updated)) {
                        return new \WP_Error('page_status_failed', $updated->get_error_message(), ['status' => 500]);
                    }
                }
                $resolver = new \WPOS\ElementorEngine\Document\DocumentResolver();
                $doc = $resolver->resolve((int) $page_id, \WPOS\ElementorEngine\Document\DocumentResolver::INTENT_READ);

                return [
                    'source' => $doc->source,
                    'base_hash' => $resolver->baseHash($doc),
                    'undo' => $converted['result']['undo'] ?? null,
                    'warnings' => $converted['result']['warnings'] ?? [],
                ];
            });
            if (is_wp_error($engine)) {
                wp_delete_post((int) $page_id, true);
                return $this->errorResponse($engine);
            }
        }

        $payload = [
            'success' => true,
            'message' => "Page '{$body['title']}' created successfully.",
            'page_id' => $page_id,
            'url' => get_permalink($page_id),
            'edit_url' => get_edit_post_link($page_id, 'raw'),
            'elementor_edit_url' => $elementor ? admin_url('post.php?post=' . $page_id . '&action=elementor') : null,
            'is_elementor' => $elementor,
        ];
        if ($engine !== null) {
            // The engine's view of the new document, for el_* calls that follow (base_hash, 01 §5).
            $payload['elementor'] = $engine;
        }

        return new \WP_REST_Response(\WPOS\Security\ContentWriteReport::annotate($payload, $page_id, (string) ($body['content'] ?? '')), 201);
    }

    /**
     * Update a page.
     */
    public function updatePage(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $post = get_post($id);
        if (!$post || $post->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$id} not found."], 404);
        }

        $post_data = ['ID' => $id];
        $updated = [];

        if (isset($body['title'])) {
            $post_data['post_title'] = sanitize_text_field($body['title']);
            $updated[] = 'title';
        }
        if (isset($body['content'])) {
            // Core-encode block attributes or kses escapes the delimiters (PG-056).
            $post_data['post_content'] = BlockMarkup::normalise($body['content']);
            $updated[] = 'content';
        }
        if (isset($body['status'])) {
            $post_data['post_status'] = $body['status'];
            $updated[] = 'status';
        }
        if (isset($body['parent'])) {
            if ($body['parent'] > 0) {
                $parent = get_post($body['parent']);
                if (!$parent || $parent->post_type !== 'page') {
                    return new \WP_REST_Response(['error' => "Parent page with ID {$body['parent']} not found."], 404);
                }
            }
            $post_data['post_parent'] = $body['parent'];
            $updated[] = 'parent';
        }
        if (isset($body['menu_order'])) {
            $post_data['menu_order'] = (int) $body['menu_order'];
            $updated[] = 'menu_order';
        }

        if (count($post_data) > 1) {
            // wp_update_post() internally wp_unslash()es its input, so we must
            // wp_slash() first or any \u escape (em-dash, smart quote, etc.) in
            // post_content has its leading backslash silently stripped.
            $result = wp_update_post(wp_slash($post_data), true);
            if (is_wp_error($result)) {
                return new \WP_REST_Response(['error' => $result->get_error_message()], 500);
            }
        }

        if (isset($body['template'])) {
            update_post_meta($id, '_wp_page_template', $body['template']);
            $updated[] = 'template';
        }

        if (isset($body['featured_image'])) {
            if ($body['featured_image'] > 0) {
                set_post_thumbnail($id, $body['featured_image']);
            } else {
                delete_post_thumbnail($id);
            }
            $updated[] = 'featured_image';
        }

        if (empty($updated)) {
            return new \WP_REST_Response(['success' => true, 'message' => 'No changes provided.']);
        }

        $payload = [
            'success' => true,
            'message' => 'Page updated: ' . implode(', ', $updated),
            'page_id' => $id,
            'updated_fields' => $updated,
        ];
        if (isset($body['content'])) {
            $payload = \WPOS\Security\ContentWriteReport::annotate($payload, $id, (string) $body['content']);
        }
        return new \WP_REST_Response($payload);
    }

    /**
     * Delete a page.
     */
    public function deletePage(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $force = $request->get_param('force') === 'true';

        $post = get_post($id);
        if (!$post || $post->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$id} not found."], 404);
        }

        $title = $post->post_title;

        if ($force) {
            $result = wp_delete_post($id, true);
        } else {
            $result = wp_trash_post($id);
        }

        if (!$result) {
            return new \WP_REST_Response(['error' => "Failed to delete page {$id}."], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => $force ? "Page '{$title}' permanently deleted." : "Page '{$title}' moved to trash.",
            'deleted_id' => $id,
        ]);
    }

    /**
     * "That post type doesn't exist" — with what DOES exist.
     *
     * A custom post type is registered by whatever plugin owns it, so a name
     * that works on one site is absent on the next. The bare message left the
     * caller with no way to recover except guessing again; returning the
     * registered types turns it into a one-step correction, and naming the
     * closest matches catches the usual cause (plugin not installed/active,
     * or a near-miss on the slug).
     */
    private function unknownPostTypeResponse(string $postType): \WP_REST_Response
    {
        $all = get_post_types([], 'objects');
        $public = [];
        $private = [];
        foreach ($all as $slug => $obj) {
            if (!empty($obj->public)) {
                $public[] = $slug;
            } else {
                $private[] = $slug;
            }
        }
        sort($public);
        sort($private);

        $needle = strtolower($postType);
        $close = array_values(array_filter(
            array_merge($public, $private),
            static function ($slug) use ($needle) {
                $s = strtolower($slug);
                return $s !== '' && (strpos($s, $needle) !== false || strpos($needle, $s) !== false);
            }
        ));

        $payload = [
            'error' => "Post type '{$postType}' does not exist on this site.",
            'reason' => 'Custom post types are registered by the plugin or theme that owns them, '
                . 'so this one is either not installed, not active, or spelled differently here.',
            'registered_post_types' => $public,
            'non_public_post_types' => $private,
        ];
        if (!empty($close)) {
            $payload['did_you_mean'] = array_slice($close, 0, 10);
        }

        return new \WP_REST_Response($payload, 400);
    }

    /**
     * Find pages by search query.
     */
    public function findPages(\WP_REST_Request $request): \WP_REST_Response
    {
        $query = $request->get_param('query');
        if (empty($query)) {
            return new \WP_REST_Response(['error' => 'Query parameter is required'], 400);
        }

        $search_content = $request->get_param('search_content') === 'true';
        $include_drafts = $request->get_param('include_drafts') !== 'false';
        $limit = min(100, max(1, (int) ($request->get_param('limit') ?? 20)));

        $statuses = ['publish', 'private'];
        if ($include_drafts) {
            $statuses[] = 'draft';
            $statuses[] = 'pending';
        }

        $args = [
            'post_type' => 'page',
            'post_status' => $statuses,
            'posts_per_page' => $limit,
            's' => $query,
            'orderby' => 'relevance',
        ];

        $query_obj = new \WP_Query($args);
        $results = [];

        foreach ($query_obj->posts as $post) {
            $is_elementor = get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder';

            $score = 0;
            if (stripos($post->post_title, $query) !== false) {
                $score += 10;
            }
            if ($post->post_name === sanitize_title($query)) {
                $score += 15;
            }
            if ($search_content && stripos($post->post_content, $query) !== false) {
                $score += 5;
            }

            $results[] = [
                'id' => $post->ID,
                'title' => $post->post_title,
                'slug' => $post->post_name,
                'status' => $post->post_status,
                'url' => get_permalink($post->ID),
                'is_elementor' => $is_elementor,
                'elementor_edit_url' => $is_elementor ? admin_url('post.php?post=' . $post->ID . '&action=elementor') : null,
                'excerpt' => wp_trim_words(\WPOS\Seo\ContentFacts::plainText((string) $post->post_content), 20),
                'relevance_score' => $score,
            ];
        }

        usort($results, fn($a, $b) => $b['relevance_score'] - $a['relevance_score']);

        return new \WP_REST_Response([
            'query' => $query,
            'results' => $results,
            'count' => count($results),
        ]);
    }

    /**
     * Duplicate a page.
     */
    public function duplicatePage(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $post = get_post($id);
        if (!$post || $post->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$id} not found."], 404);
        }

        $title = $body['new_title'] ?? "Copy of {$post->post_title}";
        $status = $body['status'] ?? 'draft';

        $new_post_data = [
            'post_type' => 'page',
            'post_title' => $title,
            'post_content' => $post->post_content,
            'post_excerpt' => $post->post_excerpt,
            'post_status' => $status,
            'post_parent' => $post->post_parent,
            'menu_order' => $post->menu_order,
        ];

        // wp_insert_post() unslashes its input: slash it, or every backslash in a
        // copied block comment (\u003c, \u0022, \\) is eaten and the copy is corrupt.
        // kses is only detached for an actor with unfiltered_html (see insertDuplicate()).
        $new_page_id = $this->insertDuplicate($request, $new_post_data);

        if (is_wp_error($new_page_id)) {
            return new \WP_REST_Response(['error' => $new_page_id->get_error_message()], is_array($new_page_id->get_error_data()) ? (int) ($new_page_id->get_error_data()['status'] ?? 500) : 500);
        }

        // Copy all post meta
        $meta = get_post_meta($id);
        foreach ($meta as $key => $values) {
            if (!\WPOS\Content\PostCopy::shouldCopyMetaKey((string) $key)) {
                continue; // source-only state: render cache, edit lock, redirect history, backups
            }
            foreach ($values as $value) {
                // add_metadata() unslashes (map_deep, objects included): slash to match.
                add_post_meta($new_page_id, $key, \WPOS\Content\PostCopy::slash(maybe_unserialize($value)));
            }
        }
        \WPOS\Elementor\PageHelper::invalidateCaches((int) $new_page_id);

        $is_elementor = get_post_meta($new_page_id, '_elementor_edit_mode', true) === 'builder';

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Page duplicated as '{$title}'.",
            'original_page_id' => $id,
            'new_page_id' => $new_page_id,
            'url' => get_permalink($new_page_id),
            'edit_url' => get_edit_post_link($new_page_id, 'raw'),
            'is_elementor' => $is_elementor,
            'elementor_edit_url' => $is_elementor ? admin_url('post.php?post=' . $new_page_id . '&action=elementor') : null,
        ], 201);
    }

    /**
     * Convert a page to Elementor.
     */
    public function convertToElementor(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');

        $post = get_post($id);
        if (!$post || $post->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$id} not found."], 404);
        }

        if (!PageHelper::isElementorActive()) {
            return $this->errorResponse(PageHelper::inactiveError());
        }

        // el_apply convert through the engine (spec/elementor-engine/09 §3): the
        // page content becomes a text-editor widget instead of being hidden
        // behind an empty layout; a published or private page is converted in
        // the acting user's draft. An earlier Elementor layout is resumed (ids
        // kept); corrupt Elementor data is refused (409).
        $route = 'POST /pages/{id}/convert-to-elementor';
        $converted = PageHelper::asUser($this->engineUserId($request), static fn () => PageHelper::convertPage($id));
        if (is_wp_error($converted)) {
            return $this->errorResponse($converted);
        }

        if (!$converted['converted']) {
            return new \WP_REST_Response([
                'success' => true,
                'message' => 'Page is already an Elementor page.',
                'page_id' => $id,
                'was_converted' => false,
                'warnings' => [$this->legacyElementorDeprecation($route, 'el_apply')],
            ]);
        }

        $result = $converted['result'];
        $inDraft = ($result['source'] ?? null) === 'draft';

        return new \WP_REST_Response(array_merge([
            'success' => true,
            'message' => $inDraft
                ? "Page '{$post->post_title}' converted to Elementor in your draft; the live page keeps its content until the draft is published (el_publish)."
                : "Page '{$post->post_title}' converted to Elementor.",
            'page_id' => $id,
            'was_converted' => true,
            'elementor_edit_url' => admin_url('post.php?post=' . $id . '&action=elementor'),
        ], $this->engineFields($result, $route, 'el_apply')));
    }

    /**
     * Get page templates.
     */
    public function getPageTemplates(\WP_REST_Request $request): \WP_REST_Response
    {
        $templates = wp_get_theme()->get_page_templates();

        $result = [
            [
                'slug' => '',
                'name' => 'Default Template',
            ],
        ];

        foreach ($templates as $slug => $name) {
            $result[] = [
                'slug' => $slug,
                'name' => $name,
            ];
        }

        // Ensure WPOS Full Width is always listed
        $slugs = array_column($result, 'slug');
        if (!in_array(\WPOS\WpMcp\PageTemplateRegistrar::TEMPLATE_SLUG, $slugs, true)) {
            $result[] = ['slug' => \WPOS\WpMcp\PageTemplateRegistrar::TEMPLATE_SLUG, 'name' => 'WPOS Full Width'];
        }

        return new \WP_REST_Response([
            'templates' => $result,
            'count' => count($result),
        ]);
    }

    // ========================================
    // Elementor Element Operations
    // ========================================

    /**
     * Get page elements: the tree the engine reads (DocumentResolver, source
     * auto, spec/elementor-engine/01 §4.1), so a published or private page
     * answers the acting user's draft when they have one; the legacy writes
     * land there (03 §4.4 rule 3), so a read right after one shows it. The
     * response keeps its legacy fields and adds the engine's `source`,
     * `has_draft` and `base_hash` (01 §5, for guarded writes).
     *
     * Refusals: 404 when the post does not exist, the engine's el_not_found /
     * el_forbidden (edit_post), and 409 elementor_data_invalid when the stored
     * `_elementor_data` read is not a JSON array or not a list of element
     * objects (the engine's el_corrupt_data, 01 §1; its envelope rides along
     * as `engine_error` when the engine raised it).
     */
    public function getPageElements(\WP_REST_Request $request): \WP_REST_Response
    {
        $page_id = (int) $request->get_param('page_id');
        $flat = $request->get_param('flat') === 'true';
        // Ids and types alone are not enough to edit a page in place: whoever
        // rewrites the tree needs every setting it must keep (H15).
        $withSettings = rest_sanitize_boolean($request->get_param('include_settings'));

        $post = get_post($page_id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Page with ID {$page_id} not found."], 404);
        }

        // Read as the acting user: the draft source auto picks is theirs (01 §4.2).
        $read = PageHelper::asUser($this->engineUserId($request), static function () use ($page_id) {
            $resolver = new \WPOS\ElementorEngine\Document\DocumentResolver();
            try {
                $doc = $resolver->resolve($page_id, \WPOS\ElementorEngine\Document\DocumentResolver::INTENT_READ, 'auto', true);
            } catch (\WPOS\ElementorEngine\EngineError $e) {
                return PageHelper::engineError($e);
            }
            if (!$doc->isElementor) {
                return ['doc' => $doc, 'elements' => [], 'base_hash' => null];
            }
            // The draft's own data, and the main post's it falls back to when empty (DocumentResolver::elements).
            if (($refusal = PageHelper::corruptDataError($doc->postId, $doc->targetId)) !== null) {
                return $refusal;
            }
            // corruptDataError() catches only data that does not decode; the engine also refuses
            // decoded data that is not a list of element objects ('{"a":1}', '[1,2]',
            // DocumentResolver::elementsCorruption). Same legacy 409, never an uncaught throw.
            try {
                $elements = $resolver->elements($doc);
            } catch (\WPOS\ElementorEngine\EngineError $e) {
                if ($e->errorCode() !== \WPOS\ElementorEngine\Contract\ErrorCodes::EL_CORRUPT_DATA) {
                    return PageHelper::engineError($e);
                }

                return new \WP_Error(
                    'elementor_data_invalid',
                    sprintf(
                        "This page's Elementor data is not a list of elements, so it cannot be read (page %d). Repair it in Elementor or restore an earlier revision first.",
                        $doc->postId
                    ),
                    ['status' => 409, 'engine_error' => $e->envelope()['error']]
                );
            }

            return ['doc' => $doc, 'elements' => $elements, 'base_hash' => $resolver->baseHash($doc)];
        });
        if (is_wp_error($read)) {
            return $this->errorResponse($read);
        }

        /** @var \WPOS\ElementorEngine\Document\DocumentRef $doc */
        $doc = $read['doc'];
        $elements = $read['elements'];
        $common = [
            'page_id' => $page_id,
            'is_elementor' => $doc->isElementor,
            'source' => $doc->source,
            'has_draft' => $doc->hasDraft,
        ];
        if ($read['base_hash'] !== null) {
            $common['base_hash'] = $read['base_hash'];
        }
        $warnings = [$this->legacyElementorDeprecation('GET /elementor/{page_id}/elements', 'el_get')];

        if (!$doc->isElementor) {
            return new \WP_REST_Response($common + [
                'elements' => [],
                'element_count' => 0,
                'warnings' => $warnings,
            ]);
        }

        if ($flat) {
            $flat_list = [];
            $this->flattenElements($elements, $flat_list, 0, $withSettings);
            return new \WP_REST_Response($common + [
                'elements' => $flat_list,
                'element_count' => count($flat_list),
                'warnings' => $warnings,
            ]);
        }

        return new \WP_REST_Response($common + [
            'elements' => $this->summarizeElements($elements, $withSettings),
            'element_count' => $this->countElements($elements),
            'warnings' => $warnings,
        ]);
    }

    /**
     * Add element to page: el_apply add through the engine (spec/elementor-engine/09 §3),
     * after a convert op when the page is not an Elementor document yet. The
     * response keeps its legacy fields and adds the engine's (outcome, source,
     * base_hash, ops, refs, undo, edit_url, warnings).
     */
    public function addElement(\WP_REST_Request $request): \WP_REST_Response
    {
        $page_id = (int) $request->get_param('page_id');
        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];

        $post = get_post($page_id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Page with ID {$page_id} not found."], 404);
        }

        if (empty($body['widget_type'])) {
            return new \WP_REST_Response(['error' => 'widget_type is required'], 400);
        }

        if (!PageHelper::isElementorActive()) {
            return $this->errorResponse(PageHelper::inactiveError());
        }

        $type = $this->normalizeWidgetType((string) $body['widget_type']);
        // "container" / "section" ask for a layout element, not a widget.
        $isLayout = in_array($type, ['container', 'section'], true);
        if (!$isLayout && !PageHelper::isRegisteredWidgetType($type)) {
            return $this->unknownWidgetTypeResponse($type);
        }

        $convert = rest_sanitize_boolean($body['convert'] ?? $request->get_param('convert') ?? false);
        $settings = $this->normalizeArrayParam($body['settings'] ?? []);
        // PageHelper::wrapInLayout: a container when Elementor's container experiment is on (Elementor 3.6+,
        // includes/elements/container.php, Elementor 4.3.5), else section > column (includes/elements/section.php,
        // column.php); ids are minted by the engine, refs name them in the result.
        $node = $isLayout
            ? PageHelper::layoutNode(null, $settings)
            : PageHelper::layoutNode($this->createWidget($type, $settings));

        $route = 'POST /elementor/{page_id}/elements';
        $result = PageHelper::asUser($this->engineUserId($request), static fn () => PageHelper::appendElement($page_id, $node, $convert));
        if (is_wp_error($result)) {
            if ($result->get_error_code() === \WPOS\ElementorEngine\Contract\ErrorCodes::EL_UNKNOWN_TYPE) {
                return $this->unknownWidgetTypeResponse($type, $result);
            }
            return $this->errorResponse($result);
        }

        $containerId = (string) ($result['refs'][PageHelper::REF_CONTAINER] ?? '');
        $draftNote = ($result['source'] ?? null) === 'draft' ? ' It was saved in your draft of the page; publish it with el_publish.' : '';

        if ($isLayout) {
            $elType = (string) $node['elType'];
            return new \WP_REST_Response(array_merge([
                'success' => true,
                'message' => "Added an empty {$elType} to page." . $draftNote,
                'page_id' => $page_id,
                'container_id' => $containerId,
                'element_id' => $containerId,
                'widget_type' => $type,
                'el_type' => $elType,
            ], $this->engineFields($result, $route, 'el_apply')), 201);
        }

        return new \WP_REST_Response(array_merge([
            'success' => true,
            'message' => "Added {$body['widget_type']} element to page." . $draftNote,
            'page_id' => $page_id,
            'container_id' => $containerId,
            'element_id' => (string) ($result['refs'][PageHelper::REF_ELEMENT] ?? ''),
            'widget_type' => $type,
        ], $this->engineFields($result, $route, 'el_apply')), 201);
    }

    /** The legacy 422 for a widget type Elementor has not registered (P0-2), with the engine's refusal when there is one. */
    private function unknownWidgetTypeResponse(string $type, ?\WP_Error $engine = null): \WP_REST_Response
    {
        $out = [
            'error' => "Unknown Elementor widget type '{$type}': no widget of that name is registered on this site, so Elementor would drop it when the page renders. Nothing was changed. Use a registered widget name (e.g. heading, text-editor, image, button), or \"container\" for a layout container.",
            'code' => 'elementor_unknown_widget_type',
            'widget_type' => $type,
        ];
        $data = $engine !== null ? $engine->get_error_data() : null;
        if (is_array($data) && isset($data['engine_error'])) {
            $out['engine_error'] = $data['engine_error'];
        }

        return new \WP_REST_Response($out, 422);
    }

    /**
     * Remove element from page: el_apply remove through the engine (09 §3).
     */
    public function removeElement(\WP_REST_Request $request): \WP_REST_Response
    {
        $page_id = (int) $request->get_param('page_id');
        $element_id = (string) $request->get_param('element_id');

        $post = get_post($page_id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Page with ID {$page_id} not found."], 404);
        }

        if (!PageHelper::isElementorActive()) {
            return $this->errorResponse(PageHelper::inactiveError());
        }

        $result = PageHelper::asUser($this->engineUserId($request), static fn () => PageHelper::removeElements($page_id, [$element_id]));
        if (is_wp_error($result)) {
            if ($result->get_error_code() === \WPOS\ElementorEngine\Contract\ErrorCodes::EL_ELEMENT_NOT_FOUND) {
                return new \WP_REST_Response([
                    'error' => "Element with ID {$element_id} not found on page.",
                    'code' => $result->get_error_code(),
                ], 404);
            }
            return $this->errorResponse($result);
        }

        return new \WP_REST_Response(array_merge([
            'success' => true,
            'message' => "Element {$element_id} removed from page.",
            'page_id' => $page_id,
            'removed_id' => $element_id,
        ], $this->engineFields($result, 'DELETE /elementor/{page_id}/elements/{element_id}', 'el_apply')));
    }

    /**
     * Clear all elements from page: el_push with no elements through the engine
     * (09 §3, WORKPLAN disagreement 2), guarded by the base_hash of the tree it
     * counted. An empty page is not written. The draft of a published page
     * whose live tree is not empty cannot be emptied (Elementor shows live for
     * an empty draft); the engine's refusal says what to do instead.
     */
    public function clearPageElements(\WP_REST_Request $request): \WP_REST_Response
    {
        $page_id = (int) $request->get_param('page_id');

        $post = get_post($page_id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Page with ID {$page_id} not found."], 404);
        }

        if (!PageHelper::isElementorActive()) {
            return $this->errorResponse(PageHelper::inactiveError());
        }

        $cleared = PageHelper::asUser($this->engineUserId($request), static fn () => PageHelper::clearPage($page_id));
        if (is_wp_error($cleared)) {
            return $this->errorResponse($cleared);
        }
        $count = $cleared['count'];
        $route = 'DELETE /elementor/{page_id}/elements';

        return new \WP_REST_Response(array_merge([
            'success' => true,
            'message' => $count > 0 ? "Cleared {$count} elements from page." : 'Page was already empty.',
            'page_id' => $page_id,
            'elements_removed' => $count,
        ], $cleared['result'] !== null
            ? $this->engineFields($cleared['result'], $route, 'el_push')
            : ['outcome' => 'noop', 'warnings' => [$this->legacyElementorDeprecation($route, 'el_push')]]));
    }

    /**
     * The engine's result fields a legacy element route adds to its response
     * (03 §5): outcome, source, base_hash, ops, refs, undo, edit_url, verify,
     * and its warnings followed by the route's el_deprecated warning.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function engineFields(array $result, string $route, string $replacement): array
    {
        $fields = array_intersect_key($result, array_flip(['outcome', 'source', 'base_hash', 'ops', 'refs', 'undo', 'edit_url', 'verify']));
        $warnings = isset($result['warnings']) && is_array($result['warnings']) ? array_values($result['warnings']) : [];
        $warnings[] = $this->legacyElementorDeprecation($route, $replacement);
        $fields['warnings'] = $warnings;

        return $fields;
    }

    /**
     * The WordPress user a legacy Elementor write runs as in the engine: the
     * verified actor (checkPermission), else the current user, else (the MCP
     * key's own session or a request token, which carry no user) the site-MCP
     * run-as administrator, as the el REST door does
     * (ElementorEngineEndpoints::permission, 01 §4.2). Elementor saves only as a
     * user who may edit the post, and the draft of a published page is that user's.
     */
    private function engineUserId(\WP_REST_Request $request): int
    {
        $actor = $request->get_attributes()[self::ACTOR_ATTR] ?? null;
        if ($actor instanceof \WP_User) {
            return (int) $actor->ID;
        }
        $current = get_current_user_id();

        return $current > 0 ? $current : \WPOS\SiteMcp\RestBridge::runUserId();
    }

    /**
     * The el_deprecated warning (spec/elementor-engine/07, 09 §3) the legacy
     * Elementor element routes add to their successful responses. Their writes
     * run through the engine (PageHelper); the site-MCP tools of the same
     * names are engine aliases (SiteMcp\Tools\ElementorAliases).
     *
     * @return array{code:string,message:string}
     */
    private function legacyElementorDeprecation(string $route, string $replacement): array
    {
        return \WPOS\ElementorEngine\Result::warning(
            \WPOS\ElementorEngine\Contract\ErrorCodes::EL_DEPRECATED,
            ['tool' => $route, 'replacement' => $replacement]
        );
    }

    /**
     * A refusal from PageHelper as this class's usual {error} response; an
     * engine refusal also carries its 07 envelope under `engine_error`.
     */
    private function errorResponse(\WP_Error $error): \WP_REST_Response
    {
        $data = $error->get_error_data();
        $out = [
            'error' => $error->get_error_message(),
            'code' => $error->get_error_code(),
        ];
        if (is_array($data) && isset($data['engine_error'])) {
            $out['engine_error'] = $data['engine_error'];
        }

        return new \WP_REST_Response($out, is_array($data) && isset($data['status']) ? (int) $data['status'] : 500);
    }

    // ========================================
    // Post Operations (any post type)
    // ========================================

    /**
     * List posts.
     */
    public function listPosts(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type') ?? 'post';
        $status = $request->get_param('status');
        $search = $request->get_param('search');
        $per_page = min(100, max(1, (int) ($request->get_param('per_page') ?? 20)));
        $page = max(1, (int) ($request->get_param('page') ?? 1));
        $orderby = $request->get_param('orderby') ?? 'date';
        $order = $request->get_param('order') ?? 'DESC';

        if (!post_type_exists($post_type)) {
            return $this->unknownPostTypeResponse($post_type);
        }

        $args = [
            'post_type' => $post_type,
            'posts_per_page' => $per_page,
            'paged' => $page,
            'orderby' => $orderby,
            'order' => strtoupper($order),
        ];

        if ($status) {
            $args['post_status'] = $status;
        } else {
            $args['post_status'] = ['publish', 'draft', 'private', 'pending'];
        }

        if ($search) {
            $args['s'] = $search;
        }

        $query = new \WP_Query($args);
        $items = [];

        foreach ($query->posts as $post) {
            $item = [
                'id' => $post->ID,
                'title' => $post->post_title,
                'slug' => $post->post_name,
                'status' => $post->post_status,
                'post_type' => $post->post_type,
                'url' => get_permalink($post->ID),
                'edit_url' => get_edit_post_link($post->ID, 'raw'),
                'date' => $post->post_date,
                'modified' => $post->post_modified,
                'excerpt' => wp_trim_words(\WPOS\Seo\ContentFacts::plainText((string) $post->post_content), 20, '...'),
            ];

            $thumbnail_id = get_post_thumbnail_id($post->ID);
            if ($thumbnail_id) {
                $item['featured_image'] = wp_get_attachment_url($thumbnail_id);
            }

            $items[] = $item;
        }

        return new \WP_REST_Response([
            'post_type' => $post_type,
            'items' => $items,
            'total' => $query->found_posts,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => $query->max_num_pages,
        ]);
    }

    /**
     * Get a single post with ACF fields.
     */
    public function getPost(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $include_acf = $request->get_param('include_acf') !== 'false';

        $post = get_post($id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Post with ID {$id} not found."], 404);
        }

        // Same fields getPage() already returns — a post can be Elementor-built
        // exactly like a page (_elementor_edit_mode === 'builder'), and its
        // post_content is just as much Elementor's fallback markup, not what
        // renders. Consumers gate raw-content editing on this.
        $is_elementor = get_post_meta($id, '_elementor_edit_mode', true) === 'builder';

        $result = [
            'id' => $post->ID,
            'title' => $post->post_title,
            'slug' => $post->post_name,
            'content' => $post->post_content,
            'excerpt' => $post->post_excerpt,
            'status' => $post->post_status,
            'post_type' => $post->post_type,
            'url' => get_permalink($post->ID),
            'edit_url' => get_edit_post_link($post->ID, 'raw'),
            'is_elementor' => $is_elementor,
            'elementor_edit_url' => $is_elementor ? admin_url('post.php?post=' . $id . '&action=elementor') : null,
            'author' => $post->post_author,
            'author_name' => get_the_author_meta('display_name', $post->post_author),
            'date' => $post->post_date,
            'modified' => $post->post_modified,
            'parent' => $post->post_parent,
            'menu_order' => $post->menu_order,
        ];

        // Featured image
        $thumbnail_id = get_post_thumbnail_id($id);
        if ($thumbnail_id) {
            $result['featured_image'] = [
                'id' => $thumbnail_id,
                'url' => wp_get_attachment_url($thumbnail_id),
                'sizes' => wp_get_attachment_image_src($thumbnail_id, 'full'),
            ];
        }

        // Taxonomies
        $taxonomies = get_object_taxonomies($post->post_type, 'names');
        $result['taxonomies'] = [];
        foreach ($taxonomies as $tax) {
            $terms = get_the_terms($id, $tax);
            if ($terms && !is_wp_error($terms)) {
                $result['taxonomies'][$tax] = array_map(function ($term) {
                    return ['id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug];
                }, $terms);
            }
        }

        // ACF fields
        if ($include_acf && function_exists('get_fields')) {
            $rawFields = get_fields($id, false);
            $formattedFields = get_fields($id, true);

            $cleanFormatted = [];
            if ($formattedFields) {
                foreach ($formattedFields as $key => $value) {
                    $cleanFormatted[$key] = $this->formatAcfValue($value);
                }
            }

            $result['acf_fields'] = $cleanFormatted;
            $result['acf_fields_raw'] = $rawFields ?: [];
        }

        return new \WP_REST_Response($result);
    }

    /**
     * Create a post.
     */
    public function createPost(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['title'])) {
            return new \WP_REST_Response(['error' => 'Title is required'], 400);
        }

        $post_type = $body['post_type'] ?? 'post';
        if (!post_type_exists($post_type)) {
            return $this->unknownPostTypeResponse($post_type);
        }

        $post_data = [
            'post_type' => $post_type,
            'post_title' => sanitize_text_field($body['title']),
            // Core-encode block attributes or kses escapes the delimiters (PG-056).
            'post_content' => BlockMarkup::normalise($body['content'] ?? ''),
            'post_excerpt' => $body['excerpt'] ?? '',
            'post_status' => $body['status'] ?? 'publish',
            'menu_order' => (int) ($body['menu_order'] ?? 0),
        ];

        if (!empty($body['parent'])) {
            $parent = get_post($body['parent']);
            if (!$parent) {
                return new \WP_REST_Response(['error' => "Parent post with ID {$body['parent']} not found."], 404);
            }
            $post_data['post_parent'] = $body['parent'];
        }

        $post_id = wp_insert_post(wp_slash($post_data), true);

        if (is_wp_error($post_id)) {
            return new \WP_REST_Response(['error' => $post_id->get_error_message()], 500);
        }

        // Featured image
        if (!empty($body['featured_image'])) {
            $attachment = get_post($body['featured_image']);
            if ($attachment && $attachment->post_type === 'attachment') {
                set_post_thumbnail($post_id, $body['featured_image']);
            }
        }

        // Taxonomies
        $taxonomies = $this->normalizeArrayParam($body['taxonomies'] ?? []);
        foreach ($taxonomies as $taxonomy => $terms) {
            if (taxonomy_exists($taxonomy)) {
                wp_set_object_terms($post_id, $terms, $taxonomy);
            }
        }

        // ACF fields
        $acf_fields = $this->normalizeArrayParam($body['acf_fields'] ?? []);
        $acf_results = [];
        if (!empty($acf_fields) && function_exists('update_field')) {
            foreach ($acf_fields as $field_name => $value) {
                if (MetaKeyGuard::acfFieldRefusal((string) $field_name) !== null) {
                    $acf_results[$field_name] = 'failed';
                    continue;
                }
                $result = update_field($field_name, $value, $post_id);
                $acf_results[$field_name] = $result ? 'set' : 'failed';
            }
        }

        return new \WP_REST_Response(\WPOS\Security\ContentWriteReport::annotate([
            'success' => true,
            'message' => "{$post_type} '{$body['title']}' created successfully.",
            'post_id' => $post_id,
            'post_type' => $post_type,
            'url' => get_permalink($post_id),
            'edit_url' => get_edit_post_link($post_id, 'raw'),
            'acf_fields_set' => $acf_results,
        ], $post_id, (string) ($body['content'] ?? '')), 201);
    }

    /**
     * Update a post.
     */
    public function updatePost(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $post = get_post($id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Post with ID {$id} not found."], 404);
        }

        $post_data = ['ID' => $id];
        $updated = [];

        if (isset($body['title'])) {
            $post_data['post_title'] = sanitize_text_field($body['title']);
            $updated[] = 'title';
        }
        if (isset($body['content'])) {
            // Core-encode block attributes or kses escapes the delimiters (PG-056).
            $post_data['post_content'] = BlockMarkup::normalise($body['content']);
            $updated[] = 'content';
        }
        if (isset($body['status'])) {
            $post_data['post_status'] = $body['status'];
            $updated[] = 'status';
        }
        if (isset($body['excerpt'])) {
            $post_data['post_excerpt'] = $body['excerpt'];
            $updated[] = 'excerpt';
        }

        if (count($post_data) > 1) {
            // See update_page above: wp_slash() before wp_update_post() to
            // protect \u escapes in post_content from internal wp_unslash().
            $result = wp_update_post(wp_slash($post_data), true);
            if (is_wp_error($result)) {
                return new \WP_REST_Response(['error' => $result->get_error_message()], 500);
            }
        }

        // Featured image
        if (isset($body['featured_image'])) {
            if ($body['featured_image'] > 0) {
                set_post_thumbnail($id, $body['featured_image']);
                $updated[] = 'featured_image';
            } else {
                delete_post_thumbnail($id);
                $updated[] = 'featured_image_removed';
            }
        }

        // Taxonomies
        $taxonomies = $this->normalizeArrayParam($body['taxonomies'] ?? []);
        foreach ($taxonomies as $taxonomy => $terms) {
            if (taxonomy_exists($taxonomy)) {
                wp_set_object_terms($id, $terms, $taxonomy);
                $updated[] = "taxonomy:{$taxonomy}";
            }
        }

        // ACF fields
        $acf_fields = $this->normalizeArrayParam($body['acf_fields'] ?? []);
        $acf_results = [];
        if (!empty($acf_fields) && function_exists('update_field')) {
            foreach ($acf_fields as $field_name => $value) {
                if (MetaKeyGuard::acfFieldRefusal((string) $field_name) !== null) {
                    $acf_results[$field_name] = 'failed';
                    continue;
                }
                $result = update_field($field_name, $value, $id);
                $acf_results[$field_name] = $result ? 'updated' : 'failed';
                $updated[] = "acf:{$field_name}";
            }
        }

        if (empty($updated)) {
            return new \WP_REST_Response(['success' => true, 'message' => 'No changes provided.', 'post_id' => $id]);
        }

        $payload = [
            'success' => true,
            'message' => 'Post updated: ' . implode(', ', $updated),
            'post_id' => $id,
            'updated_fields' => $updated,
            'acf_results' => $acf_results,
        ];
        if (isset($body['content'])) {
            $payload = \WPOS\Security\ContentWriteReport::annotate($payload, $id, (string) $body['content']);
        }
        return new \WP_REST_Response($payload);
    }

    /**
     * Delete a post.
     */
    public function deletePost(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $force = $request->get_param('force') === 'true';

        $post = get_post($id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Post with ID {$id} not found."], 404);
        }

        $title = $post->post_title;
        $post_type = $post->post_type;

        if ($force) {
            $result = wp_delete_post($id, true);
        } else {
            $result = wp_trash_post($id);
        }

        if (!$result) {
            return new \WP_REST_Response(['error' => "Failed to delete post {$id}."], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => $force
                ? "{$post_type} '{$title}' permanently deleted."
                : "{$post_type} '{$title}' moved to trash.",
            'deleted_id' => $id,
        ]);
    }

    /**
     * Duplicate a post.
     */
    public function duplicatePost(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $post = get_post($id);
        if (!$post) {
            return new \WP_REST_Response(['error' => "Post with ID {$id} not found."], 404);
        }

        $title = $body['new_title'] ?? "Copy of {$post->post_title}";
        $status = $body['status'] ?? 'draft';

        $new_post_data = [
            'post_type' => $post->post_type,
            'post_title' => $title,
            'post_content' => $post->post_content,
            'post_excerpt' => $post->post_excerpt,
            'post_status' => $status,
            'post_parent' => $post->post_parent,
            'menu_order' => $post->menu_order,
        ];

        // See duplicatePage: slash before wp_insert_post() or backslashes are eaten.
        $new_post_id = $this->insertDuplicate($request, $new_post_data);

        if (is_wp_error($new_post_id)) {
            return new \WP_REST_Response(['error' => $new_post_id->get_error_message()], is_array($new_post_id->get_error_data()) ? (int) ($new_post_id->get_error_data()['status'] ?? 500) : 500);
        }

        // Copy all post meta (includes ACF fields)
        $meta = get_post_meta($id);
        foreach ($meta as $key => $values) {
            if (!\WPOS\Content\PostCopy::shouldCopyMetaKey((string) $key)) {
                continue; // source-only state: render cache, edit lock, redirect history, backups
            }
            foreach ($values as $value) {
                // add_metadata() unslashes (map_deep, objects included): slash to match.
                add_post_meta($new_post_id, $key, \WPOS\Content\PostCopy::slash(maybe_unserialize($value)));
            }
        }
        \WPOS\Elementor\PageHelper::invalidateCaches((int) $new_post_id);

        // Copy taxonomy terms
        $taxonomies = get_object_taxonomies($post->post_type, 'names');
        foreach ($taxonomies as $tax) {
            $terms = wp_get_object_terms($id, $tax, ['fields' => 'ids']);
            if (!is_wp_error($terms)) {
                wp_set_object_terms($new_post_id, $terms, $tax);
            }
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => "{$post->post_type} duplicated as '{$title}'.",
            'original_post_id' => $id,
            'new_post_id' => $new_post_id,
            'post_type' => $post->post_type,
            'url' => get_permalink($new_post_id),
            'edit_url' => get_edit_post_link($new_post_id, 'raw'),
        ], 201);
    }

    /**
     * Mint a single-use preview link for a draft, pending, scheduled, private
     * or published post, or one of its revisions (PG-096). Saves nothing on the
     * post; the only state is the token's one-time record, which expires.
     *
     * Body: revision_id (int, or "latest"; default 0 = current content),
     * ttl_seconds (default and maximum 600).
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function createPreviewLink(\WP_REST_Request $request)
    {
        /* A preview link shows unpublished content to whoever holds the URL.
           Owner and fleet tokens carry no acting user, so edit_post cannot gate
           them: a site MCP token needs write scope here (a read token gets 403). */
        if (\WPOS\SiteMcp\RequestContext::isSet()
            && !\WPOS\SiteMcp\AccessTokens::scopeAllows(\WPOS\SiteMcp\RequestContext::scope(), \WPOS\SiteMcp\AccessTokens::SCOPE_WRITE)) {
            return new \WP_Error(
                'preview_needs_write_scope',
                sprintf('This token has "%s" scope; a preview link (it shows unpublished content) needs "write".', \WPOS\SiteMcp\RequestContext::scope()),
                ['status' => 403]
            );
        }
        $id = (int) $request->get_param('id');
        $revision = $request->get_param('revision_id');
        if ($revision !== null && $revision !== 'latest' && !is_numeric($revision)) {
            return new \WP_Error('preview_bad_revision', 'revision_id must be an integer or "latest".', ['status' => 400]);
        }
        $ttl = $request->get_param('ttl_seconds');
        $ttl = is_numeric($ttl) ? (int) $ttl : null;

        $result = \WPOS\Security\PreviewToken::mint($id, $revision === null ? 0 : $revision, $ttl);
        if (is_wp_error($result)) {
            return $result;
        }

        $response = new \WP_REST_Response(['success' => true] + $result, 201);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    /**
     * Get post types.
     */
    public function getPostTypes(\WP_REST_Request $request): \WP_REST_Response
    {
        $public_only = $request->get_param('public_only') !== 'false';

        $args = $public_only ? ['public' => true] : [];
        $post_types = get_post_types($args, 'objects');

        $result = [];
        foreach ($post_types as $pt) {
            $count = wp_count_posts($pt->name);
            $result[] = [
                'name' => $pt->name,
                'label' => $pt->label,
                'singular' => $pt->labels->singular_name,
                'public' => $pt->public,
                'hierarchical' => $pt->hierarchical,
                'has_archive' => $pt->has_archive,
                'show_in_rest' => $pt->show_in_rest,
                'supports' => get_all_post_type_supports($pt->name),
                'post_count' => [
                    'publish' => $count->publish ?? 0,
                    'draft' => $count->draft ?? 0,
                    'total' => array_sum((array) $count),
                ],
            ];
        }

        return new \WP_REST_Response([
            'post_types' => $result,
            'count' => count($result),
        ]);
    }

    /**
     * Upload media from URL.
     */
    public function uploadMedia(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['url'])) {
            return new \WP_REST_Response(['error' => 'URL is required'], 400);
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = download_url($body['url']);
        if (is_wp_error($tmp)) {
            return new \WP_REST_Response(['error' => 'Failed to download image: ' . $tmp->get_error_message()], 500);
        }

        $url_filename = basename(wp_parse_url($body['url'], PHP_URL_PATH));

        // If filename has no valid extension, detect from downloaded file's MIME type
        $ext = pathinfo($url_filename, PATHINFO_EXTENSION);
        if (empty($ext) || !wp_check_filetype($url_filename)['ext']) {
            $mime = mime_content_type($tmp);
            $mime_to_ext = [
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
                'image/webp' => 'webp', 'image/svg+xml' => 'svg',
                'application/pdf' => 'pdf', 'video/mp4' => 'mp4',
                'audio/mpeg' => 'mp3', 'application/zip' => 'zip',
            ];
            if ($mime && isset($mime_to_ext[$mime])) {
                $url_filename .= '.' . $mime_to_ext[$mime];
            }
        }

        $file_array = [
            'name' => $this->capMediaFilename($url_filename),
            'tmp_name' => $tmp,
        ];

        $post_id = (int) ($body['post_id'] ?? 0);
        // Allow fonts/SVG for this authenticated sideload only (see base64 handler).
        $svg_rejection = $this->withExtendedMediaMimes(function () use (&$attachment_id, $file_array, $post_id) {
            $attachment_id = media_handle_sideload($file_array, $post_id);
        });

        if ($svg_rejection !== null) {
            wp_delete_file($tmp);
            return new \WP_REST_Response(['error' => $svg_rejection, 'code' => 'svg_rejected'], 422);
        }
        if (is_wp_error($attachment_id)) {
            wp_delete_file($tmp);
            return new \WP_REST_Response(['error' => 'Failed to upload image: ' . $attachment_id->get_error_message()], 500);
        }

        if (!empty($body['title'])) {
            wp_update_post(['ID' => $attachment_id, 'post_title' => $body['title']]);
        }
        if (!empty($body['alt'])) {
            update_post_meta($attachment_id, '_wp_attachment_image_alt', wp_slash($body['alt']));
        }
        $this->storeAttachmentHash($attachment_id);

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Media uploaded successfully.',
            'attachment_id' => $attachment_id,
            'url' => wp_get_attachment_url($attachment_id),
            'attached_to' => $post_id ?: null,
        ], 201);
    }

    /**
     * Upload media from base64 data or raw SVG text.
     * Supports icons/images downloaded from Streamline MCP or other sources.
     */
    public function uploadMediaBase64(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['data'])) {
            return new \WP_REST_Response(['error' => 'Data is required'], 400);
        }

        if (empty($body['filename'])) {
            return new \WP_REST_Response(['error' => 'Filename is required'], 400);
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $filename = $this->capMediaFilename(sanitize_file_name($body['filename']));
        $data = $body['data'];

        // Detect if this is base64 encoded data or raw content (like SVG)
        $is_base64 = preg_match('/^[a-zA-Z0-9\/\r\n+]*={0,2}$/', $data);

        if ($is_base64) {
            // Decode base64 data
            $decoded = base64_decode($data, true);
            if ($decoded === false) {
                return new \WP_REST_Response(['error' => 'Invalid base64 data'], 400);
            }
            $file_data = $decoded;
        } else {
            // Use raw data (e.g., SVG text)
            $file_data = $data;
        }

        // A licensed stock image already in the Media Library (an earlier attempt
        // whose reply was lost to a gateway timeout, or a repeat click) is
        // returned as-is: one licence, one attachment, never duplicates.
        if (!empty($body['stock_source']['image_id']) && !empty($body['stock_source']['provider'])) {
            $existing = get_posts([
                'post_type'      => 'attachment',
                'post_status'    => ['inherit', 'private'],
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_query'     => [
                    'relation' => 'AND',
                    ['key' => 'wpos_stock_provider', 'value' => sanitize_text_field((string) $body['stock_source']['provider'])],
                    ['key' => 'wpos_stock_image_id', 'value' => sanitize_text_field((string) $body['stock_source']['image_id'])],
                ],
            ]);
            if (!empty($existing)) {
                return new \WP_REST_Response([
                    'success'       => true,
                    'message'       => 'Already in the Media Library.',
                    'attachment_id' => (int) $existing[0],
                    'url'           => wp_get_attachment_url((int) $existing[0]),
                    'attached_to'   => null,
                    'source_zip'    => null,
                    'private'       => false,
                    'duplicate'     => true,
                ], 200);
            }
        }

        // Fonts go into the WordPress Fonts Library (wp-content/fonts), NOT the
        // Media Library — they're managed as real, usable fonts (front end +
        // Elementor) instead of cluttering Media → Library. Falls through to the
        // media sideload only if the Fonts Library is unavailable (WP < 6.5) or
        // storage fails.
        if (\WPOS\Fonts\FontLibrary::isFontFilename($filename)) {
            $font_lib = new \WPOS\Fonts\FontLibrary();
            if ($font_lib->available()) {
                $source_zip_font = isset($body['source_zip']) ? sanitize_text_field((string) $body['source_zip']) : '';
                $font = $font_lib->storeFont($file_data, $filename, $source_zip_font);
                if ($font) {
                    return new \WP_REST_Response([
                        'success'  => true,
                        'message'  => $font['duplicate']
                            ? 'Font already in the Fonts Library.'
                            : 'Font added to the Fonts Library.',
                        'is_font'  => true,
                        'font'     => $font,
                    ], 201);
                }
            }
        }

        // PG-062: a file attached in WPOS chat (the backend sends
        // purpose=chat_attachment) is private until it is placed on the site.
        // Documents and anything else that is not media are never stored here
        // (they stay in the chat workspace); media becomes a private
        // attachment under an unguessable file name. See ChatAttachmentPrivacy.
        $chat_token = '';
        if (ChatAttachmentPrivacy::isChatAttachment($body)) {
            if (!ChatAttachmentPrivacy::isPlaceableMedia($filename)) {
                return new \WP_REST_Response([
                    'error' => 'Chat attachments that are not images, video, audio or fonts are not stored in the media library; keep them in the chat workspace.',
                    'code'  => ChatAttachmentPrivacy::NOT_MEDIA_CODE,
                ], 422);
            }
            $chat_token = ChatAttachmentPrivacy::newToken();
        }

        // Stage the bytes in the system temp dir, not the public uploads dir:
        // nothing reaches a public URL until WordPress has type-checked it (and
        // an SVG has been sanitised, see SvgUploadGuard).
        $tmp_file = wp_tempnam($filename);

        if (!$tmp_file || file_put_contents($tmp_file, $file_data) === false) {
            return new \WP_REST_Response(['error' => 'Failed to write temporary file'], 500);
        }

        $file_array = [
            'name' => $chat_token !== '' ? ChatAttachmentPrivacy::privateFilename($filename, $chat_token) : $filename,
            'tmp_name' => $tmp_file,
        ];
        // A private chat attachment is created private (never briefly public)
        // and keeps its original name as its title, without the token.
        $post_data = $chat_token !== ''
            ? ['post_status' => 'private', 'post_title' => (string) pathinfo($filename, PATHINFO_FILENAME)]
            : [];

        // Title from the caller, not the file's IPTC caption (stock photos embed one).
        if (!empty($body['title'])) {
            $post_data['post_title'] = sanitize_text_field((string) $body['title']);
        }
        // Record the content hash the moment the attachment row exists, BEFORE
        // WordPress generates sub-sizes. A big image can hit the gateway/PHP
        // timeout during that step; without the hash the row is orphaned and
        // every retry uploads another copy (ISS-2038).
        $received_sha = hash('sha256', $file_data);
        $hash_early = static function ($new_id) use ($received_sha) {
            update_post_meta((int) $new_id, '_wpos_sha256', $received_sha);
        };
        add_action('add_attachment', $hash_early, 1);

        $post_id = (int) ($body['post_id'] ?? 0);
        // Fonts (woff/woff2/ttf/otf/eot) and SVG are not in WordPress's default
        // upload allowlist, so a chat upload of those would be rejected here.
        // Allow them for the duration of THIS authenticated sideload only, then
        // restore the default allowlist — we do not want to open these types
        // site-wide for the normal Media Library uploader.
        try {
            $svg_rejection = $this->withExtendedMediaMimes(function () use (&$attachment_id, $file_array, $post_id, $post_data) {
                $attachment_id = media_handle_sideload($file_array, $post_id, null, $post_data);
            });
        } finally {
            remove_action('add_attachment', $hash_early, 1);
        }
        if ($svg_rejection !== null) {
            wp_delete_file($tmp_file);
            return new \WP_REST_Response(['error' => $svg_rejection, 'code' => 'svg_rejected'], 422);
        }
        if (is_wp_error($attachment_id)) {
            wp_delete_file($tmp_file);
            return new \WP_REST_Response(['error' => 'Failed to upload media: ' . $attachment_id->get_error_message()], 500);
        }

        if (!empty($body['title'])) {
            wp_update_post(['ID' => $attachment_id, 'post_title' => $body['title']]);
        }
        if (!empty($body['alt'])) {
            update_post_meta($attachment_id, '_wp_attachment_image_alt', wp_slash($body['alt']));
        }
        if ($chat_token !== '') {
            update_post_meta($attachment_id, ChatAttachmentPrivacy::META, $chat_token);
            ChatAttachmentPrivacy::reset();
        }
        // Record the content hash so a later re-upload of the same bytes can be
        // deduped (see findMediaByHash) regardless of the name it's uploaded under.
        $this->storeAttachmentHash($attachment_id, hash('sha256', $file_data));

        // Tag the attachment with the archive it was extracted from, so the
        // Files panel can group a zip's contents under one folder even though
        // each file is an independent WP media item.
        $source_zip = isset($body['source_zip']) ? sanitize_text_field((string) $body['source_zip']) : '';
        if ($source_zip !== '') {
            // Non-underscore key so it's cleanly exposed in core wp/v2/media via
            // register_post_meta(show_in_rest) — the Files panel reads it to
            // group a zip's WP-media items under one folder.
            update_post_meta($attachment_id, 'wpos_source_zip', $source_zip);
        }

        // Stock-photo provenance (Shutterstock): provider, provider image id and
        // the licence the customer's plan was charged under. Stored as plain
        // attachment meta so it can be audited from the Media Library later.
        if (!empty($body['stock_source']) && is_array($body['stock_source'])) {
            $stock = $body['stock_source'];
            $map   = [
                'provider'     => 'wpos_stock_provider',
                'image_id'     => 'wpos_stock_image_id',
                'license_id'   => 'wpos_stock_license_id',
                'license_type' => 'wpos_stock_license_type',
            ];
            foreach ($map as $field => $meta_key) {
                if (isset($stock[$field]) && $stock[$field] !== '') {
                    update_post_meta($attachment_id, $meta_key, sanitize_text_field((string) $stock[$field]));
                }
            }
        }

        // (Fonts are handled up-front via the Fonts Library and never reach
        // here, except the WP < 6.5 fallback where they stay a plain media file.)

        return new \WP_REST_Response([
            'success' => true,
            'message' => 'Media uploaded successfully from base64/raw data.',
            'attachment_id' => $attachment_id,
            'url' => wp_get_attachment_url($attachment_id),
            'attached_to' => $post_id ?: null,
            'source_zip' => $source_zip ?: null,
            'private' => $chat_token !== '',
        ], 201);
    }

    /**
     * Cap a media filename so the final file lands safely in the uploads dir.
     *
     * Linux limits a single path component to 255 bytes. WordPress does NOT
     * truncate filenames anywhere in the sideload path, so a long remote
     * basename — e.g. a Stitch/Google `lh3.googleusercontent.com/aida/<token>`
     * URL whose basename is ~290 chars — makes core's final `@copy()` into
     * wp-content/uploads/YYYY/MM/ fail with ENAMETOOLONG, which surfaces as the
     * generic, misleading "The uploaded file could not be moved to …" error.
     *
     * We keep the extension and cap the base name well under the limit, leaving
     * headroom for WP's own "-1", "-scaled", etc. suffixes. A short md5 slice
     * preserves uniqueness (and dedup still works via the content sha256 hash).
     */
    private function capMediaFilename(string $name): string
    {
        $name = wp_basename($name);
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $base = ($ext !== '') ? substr($name, 0, -(strlen($ext) + 1)) : $name;

        $maxBase = 80;
        if (strlen($base) > $maxBase) {
            $base = substr($base, 0, $maxBase - 9) . '-' . substr(md5($name), 0, 8);
        }

        return ($ext !== '') ? $base . '.' . $ext : $base;
    }

    /**
     * Run $callback with fonts and SVG temporarily added to the media-upload
     * allowlist, then restore the defaults. WordPress rejects woff/woff2/ttf/
     * otf/eot/svg by default (not in `get_allowed_mime_types()`), so a chat
     * upload of those would fail in media_handle_sideload. We scope the
     * allowance to a single authenticated sideload rather than registering a
     * global `upload_mimes` filter, so the site's normal Media Library uploader
     * is unaffected.
     *
     * Two filters are needed: `upload_mimes` adds the ext=>mime entries, and
     * `wp_check_filetype_and_ext` forces the ext/type for our known media
     * extensions (fonts are frequently sniffed as application/octet-stream by
     * finfo, which would otherwise fail WP's real-mime cross-check).
     *
     * A third, `wp_handle_sideload_prefilter`, sanitises any SVG before WordPress
     * moves it into uploads (PG-046, see Security\SvgUploadGuard). Returns the
     * refusal message when an SVG was rejected, null otherwise.
     */
    private function withExtendedMediaMimes(callable $callback): ?string
    {
        $extra = [
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'otf'   => 'font/otf',
            'eot'   => 'application/vnd.ms-fontobject',
            'svg'   => 'image/svg+xml',
            // Markdown isn't in WP's default upload allowlist, so a mirrored
            // .md document would be rejected without this.
            'md'    => 'text/markdown',
        ];

        $addMimes = static function ($mimes) use ($extra) {
            return array_merge($mimes, $extra);
        };

        $fixType = static function ($data, $file, $filename, $mimes, $real_mime = null) use ($extra) {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (isset($extra[$ext])) {
                $data['ext']  = $ext;
                $data['type'] = $extra[$ext];
                // proper_filename left untouched.
            }
            return $data;
        };

        $svgRejection = null;
        $sanitiseSvg = static function ($file) use (&$svgRejection) {
            if (!is_array($file)) {
                return $file;
            }
            $file = \WPOS\Security\SvgUploadGuard::filterSideload($file);
            if (!empty($file['error']) && is_string($file['error']) && str_starts_with($file['error'], 'SVG rejected')) {
                $svgRejection = $file['error'];
            }
            return $file;
        };

        add_filter('upload_mimes', $addMimes, 99);
        add_filter('wp_check_filetype_and_ext', $fixType, 99, 5);
        // Late priority: runs after any other plugin's prefilter has had its say.
        add_filter('wp_handle_sideload_prefilter', $sanitiseSvg, 9999);
        try {
            $callback();
        } finally {
            remove_filter('upload_mimes', $addMimes, 99);
            remove_filter('wp_check_filetype_and_ext', $fixType, 99);
            remove_filter('wp_handle_sideload_prefilter', $sanitiseSvg, 9999);
        }

        return $svgRejection;
    }

    /**
     * Compute and persist the sha256 of an attachment's original file as
     * `_wpos_sha256` post meta, so a later re-upload of identical bytes can
     * be deduped by content (see findMediaByHash) rather than by filename.
     * Best-effort — a hash failure just leaves the attachment un-deduped.
     */
    private function storeAttachmentHash(int $attachment_id, ?string $received_hash = null): void
    {
        // The hash of the bytes as RECEIVED: WordPress downsizes big images to a
        // "-scaled" file, so the stored file's hash differs and a re-upload of
        // the same bytes would never be recognised (duplicates on every retry).
        if ($received_hash) {
            update_post_meta($attachment_id, '_wpos_sha256', $received_hash);
        }
        $path = get_attached_file($attachment_id);
        if ($path && file_exists($path)) {
            $hash = @hash_file('sha256', $path);
            if ($hash && $hash !== $received_hash) {
                if ($received_hash) {
                    add_post_meta($attachment_id, '_wpos_sha256', $hash);
                } else {
                    update_post_meta($attachment_id, '_wpos_sha256', $hash);
                }
            }
        }
    }
    /**
     * Remove Fonts-Library faces registered against a now-deleted font
     * attachment's URL, and drop the family if it's left with no faces. Keeps
     * the Fonts Library from accumulating entries that point at dead media URLs
     * after a user deletes a font from the Files panel.
     */
    public function cleanupFontFacesOnAttachmentDelete($post_id): void
    {
        if (!post_type_exists('wp_font_face')) {
            return;
        }
        $url = wp_get_attachment_url((int) $post_id);
        if (!$url) {
            return;
        }
        $faces = get_posts([
            'post_type'   => 'wp_font_face',
            'post_status' => 'any',
            'numberposts' => -1,
            'suppress_filters' => true,
        ]);
        foreach ($faces as $face) {
            $s = json_decode($face->post_content, true);
            $src = is_array($s) ? (array) ($s['src'] ?? []) : [];
            if (!in_array($url, $src, true)) {
                continue;
            }
            $parent = (int) $face->post_parent;
            wp_delete_post($face->ID, true);
            // Drop the family too if it now has no remaining faces.
            if ($parent && post_type_exists('wp_font_family')) {
                $remaining = get_children([
                    'post_parent' => $parent,
                    'post_type'   => 'wp_font_face',
                    'numberposts' => 1,
                ]);
                if (empty($remaining)) {
                    wp_delete_post($parent, true);
                }
            }
        }
    }

    /**
     * GET /fonts — list every font we registered in the Fonts Library, so the
     * chat Files panel can show them in the Fonts tab (they're no longer Media
     * Library attachments).
     */
    public function listFonts(\WP_REST_Request $request): \WP_REST_Response
    {
        $lib = new \WPOS\Fonts\FontLibrary();
        return new \WP_REST_Response(['fonts' => $lib->listFonts()], 200);
    }

    /**
     * DELETE /fonts/{id} — remove a font face (and its family if that empties
     * it) plus the underlying font file.
     */
    public function deleteFont(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $lib = new \WPOS\Fonts\FontLibrary();
        if (!$lib->deleteFace($id)) {
            return new \WP_REST_Response(['error' => 'Font not found'], 404);
        }
        return new \WP_REST_Response(['success' => true, 'deleted' => $id], 200);
    }

    /**
     * Find an attachment whose stored content hash matches `hash` (sha256 hex).
     * Returns { found: true, item: <mediaItem> } or { found: false }. Only
     * attachments uploaded through this plugin carry the hash meta, so this is
     * a forward-looking dedupe (pre-existing media is still deduped by filename
     * on the client via wpcursor/v1/media/exists).
     */
    public function findMediaByHash(\WP_REST_Request $request): \WP_REST_Response
    {
        $hash = strtolower(trim((string) $request->get_param('hash')));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return new \WP_REST_Response(['error' => 'A 64-char hex sha256 hash is required'], 400);
        }

        $q = new \WP_Query([
            'post_type'      => 'attachment',
            // Private = an unplaced chat attachment (PG-062); still a dupe.
            'post_status'    => ['inherit', 'private'],
            'posts_per_page' => 1,
            'no_found_rows'  => true,
            'meta_query'     => [[
                'key'   => '_wpos_sha256',
                'value' => $hash,
            ]],
        ]);

        if (empty($q->posts)) {
            return new \WP_REST_Response(['found' => false], 200);
        }

        return new \WP_REST_Response([
            'found' => true,
            'item'  => $this->formatMediaItem($q->posts[0]),
        ], 200);
    }

    // ========================================
    // Media Library Operations
    // ========================================

    /**
     * List media library items with filtering.
     */
    public function listMedia(\WP_REST_Request $request): \WP_REST_Response
    {
        $params = $request->get_query_params();
        $per_page = min((int) ($params['per_page'] ?? 20), 100);
        $page = max((int) ($params['page'] ?? 1), 1);

        $query_args = [
            'post_type'      => 'attachment',
            // Includes unplaced chat attachments (private, PG-062) so the agent
            // can find and place them; this route is authenticated.
            'post_status'    => ['inherit', 'private'],
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'orderby'        => $params['orderby'] ?? 'date',
            'order'          => strtoupper($params['order'] ?? 'DESC'),
        ];

        if (!empty($params['search'])) {
            $query_args['s'] = sanitize_text_field($params['search']);
        }

        if (!empty($params['type'])) {
            $type = sanitize_text_field($params['type']);
            // Support shorthand types
            $type_map = [
                'image'    => 'image',
                'video'    => 'video',
                'audio'    => 'audio',
                'document' => 'application',
            ];
            if (isset($type_map[$type])) {
                $query_args['post_mime_type'] = $type_map[$type];
            } else {
                // Exact MIME type (e.g., image/jpeg)
                $query_args['post_mime_type'] = $type;
            }
        }

        if (!empty($params['date_after'])) {
            $query_args['date_query'][] = [
                'after'     => sanitize_text_field($params['date_after']),
                'inclusive' => true,
            ];
        }

        if (!empty($params['date_before'])) {
            $query_args['date_query'][] = [
                'before'    => sanitize_text_field($params['date_before']),
                'inclusive' => true,
            ];
        }

        if (!empty($params['attached_to'])) {
            $query_args['post_parent'] = (int) $params['attached_to'];
        }

        $query = new \WP_Query($query_args);
        $include_thumbnails = !empty($params['include_thumbnails']);
        $thumbnail_count = 0;

        $items = [];
        foreach ($query->posts as $post) {
            $include_image = $include_thumbnails && $thumbnail_count < 6 && str_starts_with($post->post_mime_type, 'image/');
            $items[] = $this->formatMediaItem($post, $include_image);
            if ($include_image) {
                $thumbnail_count++;
            }
        }

        return new \WP_REST_Response([
            'items' => $items,
            'total' => (int) $query->found_posts,
            'pages' => (int) $query->max_num_pages,
        ]);
    }

    /**
     * Get a single media item by ID.
     */
    public function getMedia(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment') {
            return new \WP_REST_Response(['error' => 'Attachment not found'], 404);
        }

        $include_image = !empty($request->get_param('include_image'));
        $item = $this->formatMediaItem($post, $include_image);

        return new \WP_REST_Response($item);
    }

    /**
     * Update a media item's metadata.
     */
    public function updateMedia(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment') {
            return new \WP_REST_Response(['error' => 'Attachment not found'], 404);
        }

        $body = $request->get_json_params();
        $update_data = ['ID' => $id];

        if (isset($body['title'])) {
            $update_data['post_title'] = sanitize_text_field($body['title']);
        }
        if (isset($body['caption'])) {
            $update_data['post_excerpt'] = sanitize_textarea_field($body['caption']);
        }
        if (isset($body['description'])) {
            $update_data['post_content'] = sanitize_textarea_field($body['description']);
        }

        if (count($update_data) > 1) {
            $result = wp_update_post(wp_slash($update_data), true);
            if (is_wp_error($result)) {
                return new \WP_REST_Response(['error' => $result->get_error_message()], 500);
            }
        }

        if (isset($body['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field($body['alt'])));
        }

        // Explicitly publish an unplaced chat attachment (PG-062).
        if (($body['visibility'] ?? null) === 'public') {
            ChatAttachmentPrivacy::publish($id);
        }

        $updated_post = get_post($id);
        return new \WP_REST_Response([
            'success' => true,
            'item' => $this->formatMediaItem($updated_post),
        ]);
    }

    /**
     * Delete a media item.
     */
    public function deleteMedia(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'attachment') {
            return new \WP_REST_Response(['error' => 'Attachment not found'], 404);
        }

        $force = filter_var($request->get_param('force'), FILTER_VALIDATE_BOOLEAN);
        $result = wp_delete_attachment($id, $force);

        if (!$result) {
            return new \WP_REST_Response(['error' => 'Failed to delete attachment'], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'deleted' => $id,
            'permanent' => $force,
        ]);
    }

    /**
     * Format a media item for API response.
     */
    private function formatMediaItem(\WP_Post $post, bool $includeImage = false): array
    {
        $meta = wp_get_attachment_metadata($post->ID);
        $url = wp_get_attachment_url($post->ID);
        $mime = $post->post_mime_type;

        $item = [
            'id'          => $post->ID,
            'title'       => $post->post_title,
            'alt'         => get_post_meta($post->ID, '_wp_attachment_image_alt', true) ?: '',
            'caption'     => $post->post_excerpt,
            'description' => $post->post_content,
            'url'         => $url,
            'mime_type'   => $mime,
            'file_size'   => filesize(get_attached_file($post->ID)) ?: 0,
            'date'        => $post->post_date,
            'attached_to' => $post->post_parent ?: null,
            'source_zip'  => get_post_meta($post->ID, 'wpos_source_zip', true) ?: null,
            // 'private' = attached in chat and not placed on the site yet (PG-062).
            'visibility'  => ChatAttachmentPrivacy::isPrivate((int) $post->ID) ? 'private' : 'public',
        ];

        // Add dimensions and sizes for images
        if (str_starts_with($mime, 'image/') && is_array($meta)) {
            $item['dimensions'] = [
                'width'  => $meta['width'] ?? 0,
                'height' => $meta['height'] ?? 0,
            ];

            $upload_dir = wp_get_upload_dir();
            $sizes = [];
            if (!empty($meta['sizes'])) {
                foreach ($meta['sizes'] as $size_name => $size_data) {
                    $sizes[$size_name] = [
                        'url'    => $upload_dir['baseurl'] . '/' . dirname($meta['file']) . '/' . $size_data['file'],
                        'width'  => $size_data['width'],
                        'height' => $size_data['height'],
                    ];
                }
            }
            $sizes['full'] = [
                'url'    => $url,
                'width'  => $meta['width'] ?? 0,
                'height' => $meta['height'] ?? 0,
            ];
            $item['sizes'] = $sizes;
        }

        if ($includeImage) {
            $image_data = $this->getImageBase64($post->ID);
            if ($image_data) {
                $item['image_data'] = $image_data['data'];
                $item['image_mime'] = $image_data['mime'];
            }
        }

        return $item;
    }

    /**
     * Get base64-encoded thumbnail for an attachment.
     * Returns thumbnail (150x150) by default, falls back to full if no thumbnail exists.
     * Skips SVGs and files over 2MB.
     */
    private function getImageBase64(int $id, string $size = 'thumbnail'): ?array
    {
        $mime = get_post_mime_type($id);
        if (!$mime || !str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return null;
        }

        // Try the requested size first
        $image = image_get_intermediate_size($id, $size);
        if ($image) {
            $upload_dir = wp_get_upload_dir();
            $file_path = $upload_dir['basedir'] . '/' . $image['path'];
        } else {
            // Fall back to full file
            $file_path = get_attached_file($id);
        }

        if (!$file_path || !file_exists($file_path)) {
            return null;
        }

        // Cap at 2MB
        if (filesize($file_path) > 2 * 1024 * 1024) {
            return null;
        }

        $data = file_get_contents($file_path);
        if ($data === false) {
            return null;
        }

        return [
            'data' => base64_encode($data),
            'mime' => $mime,
        ];
    }

    // ========================================
    // CPT Template Operations
    // ========================================

    private const CPT_OPTION_NAME = 'wpos_cpt_templates';

    /**
     * Get all CPT templates.
     */
    public function getAllCptTemplates(\WP_REST_Request $request): \WP_REST_Response
    {
        $mappings = get_option(self::CPT_OPTION_NAME, []);
        $result = [];

        foreach ($mappings as $postType => $templates) {
            $postTypeObj = get_post_type_object($postType);

            $entry = [
                'post_type' => $postType,
                'post_type_label' => $postTypeObj ? $postTypeObj->labels->singular_name : $postType,
                'single_template' => null,
                'archive_template' => null,
            ];

            if (!empty($templates['single'])) {
                $page = get_post($templates['single']);
                if ($page) {
                    $entry['single_template'] = [
                        'page_id' => $page->ID,
                        'title' => $page->post_title,
                        'url' => get_permalink($page->ID),
                        'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                        'status' => $page->post_status,
                    ];
                }
            }

            if (!empty($templates['archive'])) {
                $page = get_post($templates['archive']);
                if ($page) {
                    $entry['archive_template'] = [
                        'page_id' => $page->ID,
                        'title' => $page->post_title,
                        'url' => get_permalink($page->ID),
                        'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                        'status' => $page->post_status,
                    ];
                }
            }

            $result[] = $entry;
        }

        // List CPTs without templates
        $postTypes = get_post_types(['public' => true, '_builtin' => false], 'objects');
        foreach ($postTypes as $postType) {
            $found = false;
            foreach ($result as $entry) {
                if ($entry['post_type'] === $postType->name) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $result[] = [
                    'post_type' => $postType->name,
                    'post_type_label' => $postType->labels->singular_name,
                    'single_template' => null,
                    'archive_template' => null,
                ];
            }
        }

        return new \WP_REST_Response([
            'templates' => $result,
            'count' => count($result),
        ]);
    }

    /**
     * Get CPT template for a specific post type.
     */
    public function getCptTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $postTypeObj = get_post_type_object($post_type);

        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }

        $mappings = get_option(self::CPT_OPTION_NAME, []);
        $templates = $mappings[$post_type] ?? [];

        $result = [
            'post_type' => $post_type,
            'post_type_label' => $postTypeObj->labels->singular_name,
            'has_archive' => $postTypeObj->has_archive,
            'single_template' => null,
            'archive_template' => null,
            'preview_urls' => [],
        ];

        if (!empty($templates['single'])) {
            $page = get_post($templates['single']);
            if ($page) {
                $result['single_template'] = [
                    'page_id' => $page->ID,
                    'title' => $page->post_title,
                    'url' => get_permalink($page->ID),
                    'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                    'status' => $page->post_status,
                ];
            }
        }

        if (!empty($templates['archive'])) {
            $page = get_post($templates['archive']);
            if ($page) {
                $result['archive_template'] = [
                    'page_id' => $page->ID,
                    'title' => $page->post_title,
                    'url' => get_permalink($page->ID),
                    'edit_url' => admin_url('post.php?post=' . $page->ID . '&action=elementor'),
                    'status' => $page->post_status,
                ];
            }
        }

        $samplePost = get_posts([
            'post_type' => $post_type,
            'posts_per_page' => 1,
            'post_status' => 'publish',
        ]);

        if ($samplePost) {
            $result['preview_urls']['single'] = get_permalink($samplePost[0]->ID);
        }

        if ($postTypeObj->has_archive) {
            $result['preview_urls']['archive'] = get_post_type_archive_link($post_type);
        }

        return new \WP_REST_Response($result);
    }

    /**
     * Set CPT single template.
     */
    public function setCptSingleTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        if (empty($body['page_id'])) {
            return new \WP_REST_Response(['error' => 'page_id is required'], 400);
        }

        $page = get_post($body['page_id']);
        if (!$page || $page->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$body['page_id']} not found."], 404);
        }

        // Block-editor pages render too: views/cpt-template.php falls back to the_content when the
        // page has no Elementor data, so only the edit link depends on the builder.
        $isElementor = get_post_meta($body['page_id'], '_elementor_edit_mode', true) === 'builder';

        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['single'] = $body['page_id'];
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        $samplePost = get_posts([
            'post_type' => $post_type,
            'posts_per_page' => 1,
            'post_status' => 'publish',
        ]);

        $response = [
            'success' => true,
            'message' => "Single template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $body['page_id'],
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $body['page_id'] . '&action=' . ($isElementor ? 'elementor' : 'edit')),
            'preview_url' => $samplePost ? get_permalink($samplePost[0]->ID) : null,
        ];
        $warning = CptTargets::staticBlockPageWarning((int) $body['page_id'], 'single');
        if ($warning !== null) {
            $response['warning'] = $warning;
        }

        return new \WP_REST_Response($response);
    }

    /**
     * Set CPT archive template.
     */
    public function setCptArchiveTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        if (!$postTypeObj->has_archive) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not have archives enabled."], 400);
        }

        if (empty($body['page_id'])) {
            return new \WP_REST_Response(['error' => 'page_id is required'], 400);
        }

        $page = get_post($body['page_id']);
        if (!$page || $page->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$body['page_id']} not found."], 404);
        }

        // Block-editor pages render too: views/cpt-template.php falls back to the_content when the
        // page has no Elementor data, so only the edit link depends on the builder.
        $isElementor = get_post_meta($body['page_id'], '_elementor_edit_mode', true) === 'builder';

        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['archive'] = $body['page_id'];
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        $response = [
            'success' => true,
            'message' => "Archive template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $body['page_id'],
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $body['page_id'] . '&action=' . ($isElementor ? 'elementor' : 'edit')),
            'preview_url' => get_post_type_archive_link($post_type),
        ];
        $warning = CptTargets::staticBlockPageWarning((int) $body['page_id'], 'archive');
        if ($warning !== null) {
            $response['warning'] = $warning;
        }

        return new \WP_REST_Response($response);
    }

    /**
     * Remove CPT template.
     */
    public function removeCptTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $template_type = $request->get_param('template_type') ?? 'both';

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }

        $validTypes = ['single', 'archive', 'both'];
        if (!in_array($template_type, $validTypes)) {
            return new \WP_REST_Response(['error' => 'Invalid template_type. Use: single, archive, or both.'], 400);
        }

        $mappings = get_option(self::CPT_OPTION_NAME, []);

        if (!isset($mappings[$post_type])) {
            return new \WP_REST_Response([
                'success' => true,
                'message' => "No templates were set for '{$post_type}'.",
                'removed' => [],
            ]);
        }

        $removed = [];

        if ($template_type === 'single' || $template_type === 'both') {
            if (isset($mappings[$post_type]['single'])) {
                unset($mappings[$post_type]['single']);
                $removed[] = 'single';
            }
        }

        if ($template_type === 'archive' || $template_type === 'both') {
            if (isset($mappings[$post_type]['archive'])) {
                unset($mappings[$post_type]['archive']);
                $removed[] = 'archive';
            }
        }

        if (empty($mappings[$post_type])) {
            unset($mappings[$post_type]);
        }

        update_option(self::CPT_OPTION_NAME, $mappings, false);

        return new \WP_REST_Response([
            'success' => true,
            'message' => empty($removed)
                ? "No templates to remove for '{$post_type}'."
                : "Removed " . implode(' and ', $removed) . " template(s) for '{$post_type}'.",
            'removed' => $removed,
        ]);
    }

    /**
     * Create CPT single template.
     */
    public function createCptSingleTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        $title = $body['title'] ?? "{$postTypeObj->labels->singular_name} Single Template";

        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            return new \WP_REST_Response(['error' => $pageId->get_error_message()], 500);
        }

        // Initialize as an empty Elementor page through Elementor's document API
        // (Document::set_is_built_with_elementor + Document::save, core/base/document.php,
        // Elementor 2.0-4.3.5), never a raw _elementor_data write (spec 03 §4.4 rule 1).
        CptTemplateTools::initEmptyElementorPage((int) $pageId);

        // Store preview post context
        if (!empty($body['preview_post_id'])) {
            update_post_meta($pageId, '_wpos_cpt_preview_post', $body['preview_post_id']);
        } else {
            $samplePost = get_posts([
                'post_type' => $post_type,
                'posts_per_page' => 1,
                'post_status' => 'publish',
            ]);
            if ($samplePost) {
                update_post_meta($pageId, '_wpos_cpt_preview_post', $samplePost[0]->ID);
            }
        }

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'single');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as template
        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['single'] = $pageId;
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        $previewPostId = get_post_meta($pageId, '_wpos_cpt_preview_post', true);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Created single template '{$title}' for {$postTypeObj->labels->singular_name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'preview_url' => $previewPostId ? get_permalink($previewPostId) : null,
            'preview_post_id' => $previewPostId ?: null,
        ], 201);
    }

    /**
     * Create CPT archive template.
     */
    public function createCptArchiveTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        if (!$postTypeObj->has_archive) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not have archives enabled."], 400);
        }

        $title = $body['title'] ?? "{$postTypeObj->labels->name} Archive Template";

        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            return new \WP_REST_Response(['error' => $pageId->get_error_message()], 500);
        }

        // Initialize as an empty Elementor page through Elementor's document API
        // (Document::set_is_built_with_elementor + Document::save, core/base/document.php,
        // Elementor 2.0-4.3.5), never a raw _elementor_data write (spec 03 §4.4 rule 1).
        CptTemplateTools::initEmptyElementorPage((int) $pageId);

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'archive');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as template
        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['archive'] = $pageId;
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Created archive template '{$title}' for {$postTypeObj->labels->name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'preview_url' => get_post_type_archive_link($post_type),
        ], 201);
    }

    /**
     * Set CPT header template.
     */
    public function setCptHeaderTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        if (empty($body['page_id'])) {
            return new \WP_REST_Response(['error' => 'page_id is required'], 400);
        }

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        $page = get_post($body['page_id']);
        if (!$page || $page->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$body['page_id']} not found."], 404);
        }

        $isElementor = get_post_meta($body['page_id'], '_elementor_edit_mode', true) === 'builder';
        if (!$isElementor) {
            return new \WP_REST_Response(['error' => "Page {$body['page_id']} is not an Elementor page."], 400);
        }

        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['header'] = (int) $body['page_id'];
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Header template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $body['page_id'],
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $body['page_id'] . '&action=elementor'),
        ]);
    }

    /**
     * Set CPT footer template.
     */
    public function setCptFooterTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        if (empty($body['page_id'])) {
            return new \WP_REST_Response(['error' => 'page_id is required'], 400);
        }

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        $page = get_post($body['page_id']);
        if (!$page || $page->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$body['page_id']} not found."], 404);
        }

        $isElementor = get_post_meta($body['page_id'], '_elementor_edit_mode', true) === 'builder';
        if (!$isElementor) {
            return new \WP_REST_Response(['error' => "Page {$body['page_id']} is not an Elementor page."], 400);
        }

        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['footer'] = (int) $body['page_id'];
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Footer template for '{$postTypeObj->labels->singular_name}' set to page '{$page->post_title}'.",
            'post_type' => $post_type,
            'page_id' => $body['page_id'],
            'page_title' => $page->post_title,
            'edit_url' => admin_url('post.php?post=' . $body['page_id'] . '&action=elementor'),
        ]);
    }

    /**
     * Create CPT header template.
     */
    public function createCptHeaderTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        $title = $body['title'] ?? "{$postTypeObj->labels->singular_name} Header Template";

        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            return new \WP_REST_Response(['error' => $pageId->get_error_message()], 500);
        }

        // Initialize as an empty Elementor page through Elementor's document API
        // (Document::set_is_built_with_elementor + Document::save, core/base/document.php,
        // Elementor 2.0-4.3.5), never a raw _elementor_data write (spec 03 §4.4 rule 1).
        CptTemplateTools::initEmptyElementorPage((int) $pageId);

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'header');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as template
        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['header'] = $pageId;
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Created header template '{$title}' for {$postTypeObj->labels->singular_name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'note' => 'Add your header widgets to this page. It will render at the top of CPT pages in Canvas mode.',
        ], 201);
    }

    /**
     * Create CPT footer template.
     */
    public function createCptFooterTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }
        if (!CptTargets::isTemplateable($post_type)) {
            return new \WP_REST_Response(['error' => CptTargets::refusal($post_type)], 422);
        }

        $title = $body['title'] ?? "{$postTypeObj->labels->singular_name} Footer Template";

        $pageId = wp_insert_post([
            'post_type' => 'page',
            'post_title' => $title,
            'post_status' => 'publish',
            'post_content' => '',
        ], true);

        if (is_wp_error($pageId)) {
            return new \WP_REST_Response(['error' => $pageId->get_error_message()], 500);
        }

        // Initialize as an empty Elementor page through Elementor's document API
        // (Document::set_is_built_with_elementor + Document::save, core/base/document.php,
        // Elementor 2.0-4.3.5), never a raw _elementor_data write (spec 03 §4.4 rule 1).
        CptTemplateTools::initEmptyElementorPage((int) $pageId);

        // Store template metadata
        update_post_meta($pageId, '_wpos_cpt_template_type', 'footer');
        update_post_meta($pageId, '_wpos_cpt_template_for', $post_type);

        // Set as template
        $mappings = get_option(self::CPT_OPTION_NAME, []);
        if (!isset($mappings[$post_type])) {
            $mappings[$post_type] = [];
        }
        $mappings[$post_type]['footer'] = $pageId;
        update_option(self::CPT_OPTION_NAME, $mappings, false);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Created footer template '{$title}' for {$postTypeObj->labels->singular_name}.",
            'page_id' => $pageId,
            'title' => $title,
            'post_type' => $post_type,
            'edit_url' => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'note' => 'Add your footer widgets to this page. It will render at the bottom of CPT pages in Canvas mode.',
        ], 201);
    }

    /**
     * Remove CPT header/footer template.
     */
    public function removeCptHeaderFooterTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $post_type = $request->get_param('post_type');
        $body = $request->get_json_params();

        $postTypeObj = get_post_type_object($post_type);
        if (!$postTypeObj) {
            return new \WP_REST_Response(['error' => "Post type '{$post_type}' does not exist."], 404);
        }

        $template_type = $body['template_type'] ?? 'both_hf';
        $validTypes = ['header', 'footer', 'both_hf'];
        if (!in_array($template_type, $validTypes)) {
            return new \WP_REST_Response(['error' => "Invalid template_type. Use: header, footer, or both_hf."], 400);
        }

        $mappings = get_option(self::CPT_OPTION_NAME, []);
        $removed = [];

        if (isset($mappings[$post_type])) {
            if ($template_type === 'header' || $template_type === 'both_hf') {
                if (isset($mappings[$post_type]['header'])) {
                    unset($mappings[$post_type]['header']);
                    $removed[] = 'header';
                }
            }

            if ($template_type === 'footer' || $template_type === 'both_hf') {
                if (isset($mappings[$post_type]['footer'])) {
                    unset($mappings[$post_type]['footer']);
                    $removed[] = 'footer';
                }
            }

            if (empty($mappings[$post_type])) {
                unset($mappings[$post_type]);
            }

            update_option(self::CPT_OPTION_NAME, $mappings, false);
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => empty($removed)
                ? "No header/footer templates to remove for '{$post_type}'."
                : "Removed " . implode(' and ', $removed) . " template(s) for '{$post_type}'.",
            'removed' => $removed,
        ]);
    }

    /**
     * Set CPT preview post.
     */
    public function setCptPreviewPost(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        if (empty($body['template_page_id']) || empty($body['preview_post_id'])) {
            return new \WP_REST_Response(['error' => 'template_page_id and preview_post_id are required'], 400);
        }

        $page = get_post($body['template_page_id']);
        if (!$page || $page->post_type !== 'page') {
            return new \WP_REST_Response(['error' => "Page with ID {$body['template_page_id']} not found."], 404);
        }

        $previewPost = get_post($body['preview_post_id']);
        if (!$previewPost) {
            return new \WP_REST_Response(['error' => "Post with ID {$body['preview_post_id']} not found."], 404);
        }

        update_post_meta($body['template_page_id'], '_wpos_cpt_preview_post', $body['preview_post_id']);

        return new \WP_REST_Response([
            'success' => true,
            'message' => "Preview post set to '{$previewPost->post_title}' for template page.",
            'template_page_id' => $body['template_page_id'],
            'preview_post_id' => $body['preview_post_id'],
            'preview_post_title' => $previewPost->post_title,
            'preview_url' => get_permalink($body['preview_post_id']),
        ]);
    }

    /**
     * List CPT post types with template status.
     */
    public function listCptPostTypes(\WP_REST_Request $request): \WP_REST_Response
    {
        $include_builtin = $request->get_param('include_builtin') === 'true';

        $args = ['public' => true];
        if (!$include_builtin) {
            $args['_builtin'] = false;
        }

        $postTypes = get_post_types($args, 'objects');
        $mappings = get_option(self::CPT_OPTION_NAME, []);
        $result = [];

        foreach ($postTypes as $postType) {
            $templates = $mappings[$postType->name] ?? [];

            $counts = wp_count_posts($postType->name);
            $publishedCount = isset($counts->publish) ? $counts->publish : 0;

            $entry = [
                'slug' => $postType->name,
                'label' => $postType->labels->singular_name,
                'plural_label' => $postType->labels->name,
                'has_archive' => $postType->has_archive,
                'published_count' => $publishedCount,
                'has_single_template' => !empty($templates['single']),
                'has_archive_template' => !empty($templates['archive']),
                'single_template_page_id' => $templates['single'] ?? null,
                'archive_template_page_id' => $templates['archive'] ?? null,
            ];

            if ($publishedCount > 0) {
                $samplePost = get_posts([
                    'post_type' => $postType->name,
                    'posts_per_page' => 1,
                    'post_status' => 'publish',
                ]);
                if ($samplePost) {
                    $entry['sample_single_url'] = get_permalink($samplePost[0]->ID);
                }
            }

            if ($postType->has_archive) {
                $entry['archive_url'] = get_post_type_archive_link($postType->name);
            }

            $result[] = $entry;
        }

        return new \WP_REST_Response([
            'post_types' => $result,
            'count' => count($result),
        ]);
    }

    // ========================================
    // Helper Methods
    // ========================================

    private function normalizeArrayParam(array|string $param): array
    {
        if (is_array($param)) {
            return $param;
        }

        if (is_string($param) && !empty($param)) {
            $decoded = json_decode($param, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function formatAcfValue(mixed $value): mixed
    {
        if (is_null($value) || $value === '') {
            return $value;
        }

        if (is_array($value) && isset($value['url']) && isset($value['type'])) {
            return $value['url'];
        }

        if (is_array($value) && !empty($value)) {
            $first = reset($value);
            if (is_array($first) && isset($first['url']) && isset($first['type'])) {
                return array_map(fn($img) => $img['url'] ?? $img, $value);
            }
        }

        if (is_object($value) && $value instanceof \WP_Post) {
            return ['id' => $value->ID, 'title' => $value->post_title];
        }

        if (is_object($value) && $value instanceof \WP_Term) {
            return ['id' => $value->term_id, 'name' => $value->name];
        }

        if (is_object($value) && $value instanceof \WP_User) {
            return ['id' => $value->ID, 'name' => $value->display_name];
        }

        if (is_array($value)) {
            return array_map([$this, 'formatAcfValue'], $value);
        }

        return $value;
    }

    // Elementor Helpers
    private function generateElementId(): string
    {
        return bin2hex(random_bytes(4));
    }

    private function normalizeWidgetType(string $widgetType): string
    {
        if (strpos($widgetType, 'ewb-') === 0) {
            $widgetType = 'ewb_' . substr($widgetType, 4);
        }

        if (strpos($widgetType, 'ewb_') === 0) {
            $widgetType = str_replace('-', '_', $widgetType);
        }

        return $widgetType;
    }

    private function createWidget(string $widgetType, array $settings = []): array
    {
        return [
            'id' => $this->generateElementId(),
            'elType' => 'widget',
            'widgetType' => $this->normalizeWidgetType($widgetType),
            'settings' => array_merge([
                '_margin' => ['unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => true],
                '_padding' => ['unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => true],
            ], $settings),
            'elements' => [],
        ];
    }

    private function flattenElements(array $elements, array &$result, int $depth = 0, bool $withSettings = false, ?string $parentId = null): void
    {
        foreach ($elements as $element) {
            $item = [
                'id' => $element['id'],
                'type' => $element['elType'],
                'depth' => $depth,
            ];

            if ($withSettings) {
                $item['parent_id'] = $parentId;
                $item['settings'] = !empty($element['settings']) ? $element['settings'] : new \stdClass();
            }

            if ($element['elType'] === 'widget') {
                $item['widget_type'] = $element['widgetType'];
            }

            $result[] = $item;

            if (!empty($element['elements'])) {
                $this->flattenElements($element['elements'], $result, $depth + 1, $withSettings, (string) $element['id']);
            }
        }
    }

    private function summarizeElements(array $elements, bool $withSettings = false): array
    {
        $result = [];

        foreach ($elements as $element) {
            $item = [
                'id' => $element['id'],
                'type' => $element['elType'],
            ];

            if ($withSettings) {
                $item['settings'] = !empty($element['settings']) ? $element['settings'] : new \stdClass();
            }

            if ($element['elType'] === 'widget') {
                $item['widget_type'] = $element['widgetType'];
            }

            if (!empty($element['elements'])) {
                $item['children'] = $this->summarizeElements($element['elements'], $withSettings);
            }

            $result[] = $item;
        }

        return $result;
    }

    private function countElements(array $elements): int
    {
        $count = count($elements);

        foreach ($elements as $element) {
            if (!empty($element['elements'])) {
                $count += $this->countElements($element['elements']);
            }
        }

        return $count;
    }

    // =========================================================================
    // Site-wide Header/Footer Handlers
    // =========================================================================

    /**
     * Get site header/footer info.
     */
    public function getSiteHeaderFooter(\WP_REST_Request $request): \WP_REST_Response
    {
        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $info = $siteHeaderFooter->getInfo();
        $info['not_found_page'] = \WPOS\WpMcp\NotFoundPage::info();
        return new \WP_REST_Response($info);
    }

    /**
     * Get the site 404 page (PG-036).
     */
    public function getSite404Page(\WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response(\WPOS\WpMcp\NotFoundPage::info());
    }

    /**
     * Set the site 404 page (PG-036): a page rendered with status 404 on
     * every missing URL, inside the site header/footer.
     */
    public function setSite404Page(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = (array) $request->get_json_params();
        $pageId = (int) ($body['page_id'] ?? 0);

        if (!$pageId) {
            return new \WP_REST_Response(['success' => false, 'error' => 'page_id is required'], 400);
        }

        $options = [];
        if (isset($body['cache_max_age'])) {
            $options['cache_max_age'] = $body['cache_max_age'];
        }

        $result = (new \WPOS\WpMcp\NotFoundPage())->set($pageId, $options);

        return new \WP_REST_Response($result, $result['success'] ? 200 : 400);
    }

    /**
     * Clear the site 404 page (PG-036). The page itself is kept.
     */
    public function clearSite404Page(\WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response((new \WPOS\WpMcp\NotFoundPage())->clear());
    }

    /**
     * Which host page caches / CDNs this site has, and what is waiting to be purged.
     */
    public function getPageCacheStatus(\WP_REST_Request $request): \WP_REST_Response
    {
        $known = \WPOS\Cache\PageCachePurge::known();
        $detected = \WPOS\Cache\PageCachePurge::detect();

        return new \WP_REST_Response([
            'detected' => array_map(static fn(string $id): array => ['id' => $id, 'label' => $known[$id] ?? $id], $detected),
            'known' => array_keys($known),
            'pending' => \WPOS\Cache\PageCachePurge::pending(),
        ]);
    }

    /**
     * Purge the host page cache / CDN now: everything, or the pages of some posts.
     *
     * Site-wide changes already purge everything at the end of their request;
     * this is the agent's handle for anything else (an option, a snippet, an
     * SEO change) and for re-checking after a purge the host refused.
     */
    public function purgePageCache(\WP_REST_Request $request): \WP_REST_Response
    {
        $postIds = $request->get_param('post_ids');
        $postIds = is_array($postIds) ? array_values(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)) : [];
        $scope = (string) ($request->get_param('scope') ?: ($postIds ? 'posts' : 'all'));

        if ($scope === 'posts' && !$postIds) {
            return new \WP_REST_Response(['error' => 'post_ids is required when scope is "posts"'], 400);
        }
        if ($scope !== 'posts' && $scope !== 'all') {
            return new \WP_REST_Response(['error' => 'scope must be "all" or "posts"'], 400);
        }
        if ($scope === 'posts') {
            $postIds = array_slice($postIds, 0, 200);
        }

        $result = \WPOS\Cache\PageCachePurge::purge($scope, $postIds, ['requested']);
        $result['success'] = true;
        $result['message'] = $result['detected']
            ? sprintf('Purged %s on: %s.', $scope === 'all' ? 'every page' : count($result['post_ids']) . ' page(s)', implode(', ', array_keys($result['hosts'])))
            : 'No host page cache or CDN this plugin can purge was detected. If the site sits behind one, purge it from the host (for example the hosting connector).';

        return new \WP_REST_Response($result);
    }

    /**
     * Set site header.
     */
    public function setSiteHeader(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $pageId = (int) ($body['page_id'] ?? 0);

        if (!$pageId) {
            return new \WP_REST_Response(['error' => 'page_id is required'], 400);
        }

        // Build options from request body
        $options = [];
        if (isset($body['enabled'])) {
            $options['enabled'] = (bool) $body['enabled'];
        }
        if (isset($body['display_targets'])) {
            $options['display_targets'] = (array) $body['display_targets'];
        }
        if (isset($body['include_pages'])) {
            $options['include_pages'] = (array) $body['include_pages'];
        }
        if (isset($body['exclude_pages'])) {
            $options['exclude_pages'] = (array) $body['exclude_pages'];
        }
        if (isset($body['sticky'])) {
            $options['sticky'] = (bool) $body['sticky'];
        }
        if (isset($body['animation'])) {
            $options['animation'] = (bool) $body['animation'];
        }

        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->setHeader($pageId, $options);

        $status = $result['success'] ? 200 : 400;
        return new \WP_REST_Response($result, $status);
    }

    /**
     * Set site footer.
     */
    public function setSiteFooter(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $pageId = (int) ($body['page_id'] ?? 0);

        if (!$pageId) {
            return new \WP_REST_Response(['error' => 'page_id is required'], 400);
        }

        // Build options from request body
        $options = [];
        if (isset($body['enabled'])) {
            $options['enabled'] = (bool) $body['enabled'];
        }
        if (isset($body['display_targets'])) {
            $options['display_targets'] = (array) $body['display_targets'];
        }
        if (isset($body['include_pages'])) {
            $options['include_pages'] = (array) $body['include_pages'];
        }
        if (isset($body['exclude_pages'])) {
            $options['exclude_pages'] = (array) $body['exclude_pages'];
        }

        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->setFooter($pageId, $options);

        $status = $result['success'] ? 200 : 400;
        return new \WP_REST_Response($result, $status);
    }

    /**
     * Create site header.
     */
    public function createSiteHeader(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $title = $body['title'] ?? null;

        // Build options from request body
        $options = [];
        if (isset($body['display_targets'])) {
            $options['display_targets'] = (array) $body['display_targets'];
        }
        if (isset($body['include_pages'])) {
            $options['include_pages'] = (array) $body['include_pages'];
        }
        if (isset($body['exclude_pages'])) {
            $options['exclude_pages'] = (array) $body['exclude_pages'];
        }
        if (isset($body['sticky'])) {
            $options['sticky'] = (bool) $body['sticky'];
        }
        if (isset($body['animation'])) {
            $options['animation'] = (bool) $body['animation'];
        }

        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->createHeader($title, $options);

        $status = $result['success'] ? 200 : 400;
        return new \WP_REST_Response($result, $status);
    }

    /**
     * Create site footer.
     */
    public function createSiteFooter(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        $title = $body['title'] ?? null;

        // Build options from request body
        $options = [];
        if (isset($body['display_targets'])) {
            $options['display_targets'] = (array) $body['display_targets'];
        }
        if (isset($body['include_pages'])) {
            $options['include_pages'] = (array) $body['include_pages'];
        }
        if (isset($body['exclude_pages'])) {
            $options['exclude_pages'] = (array) $body['exclude_pages'];
        }

        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->createFooter($title, $options);

        $status = $result['success'] ? 200 : 400;
        return new \WP_REST_Response($result, $status);
    }

    /**
     * Remove site header.
     */
    public function removeSiteHeader(\WP_REST_Request $request): \WP_REST_Response
    {
        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->removeHeader();
        return new \WP_REST_Response($result);
    }

    /**
     * Remove site footer.
     */
    public function removeSiteFooter(\WP_REST_Request $request): \WP_REST_Response
    {
        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->removeFooter();
        return new \WP_REST_Response($result);
    }

    /**
     * Update site header conditions.
     */
    public function updateSiteHeaderConditions(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        // Build conditions from request body
        $conditions = [];
        if (isset($body['display_targets'])) {
            $conditions['display_targets'] = (array) $body['display_targets'];
        }
        if (isset($body['include_pages'])) {
            $conditions['include_pages'] = (array) $body['include_pages'];
        }
        if (isset($body['exclude_pages'])) {
            $conditions['exclude_pages'] = (array) $body['exclude_pages'];
        }
        if (isset($body['sticky'])) {
            $conditions['sticky'] = (bool) $body['sticky'];
        }
        if (isset($body['animation'])) {
            $conditions['animation'] = (bool) $body['animation'];
        }
        if (isset($body['enabled'])) {
            $conditions['enabled'] = (bool) $body['enabled'];
        }

        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->updateHeaderConditions($conditions);

        $status = $result['success'] ? 200 : 400;
        return new \WP_REST_Response($result, $status);
    }

    /**
     * Update site footer conditions.
     */
    public function updateSiteFooterConditions(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();

        // Build conditions from request body
        $conditions = [];
        if (isset($body['display_targets'])) {
            $conditions['display_targets'] = (array) $body['display_targets'];
        }
        if (isset($body['include_pages'])) {
            $conditions['include_pages'] = (array) $body['include_pages'];
        }
        if (isset($body['exclude_pages'])) {
            $conditions['exclude_pages'] = (array) $body['exclude_pages'];
        }
        if (isset($body['enabled'])) {
            $conditions['enabled'] = (bool) $body['enabled'];
        }

        $siteHeaderFooter = new \WPOS\WpMcp\SiteHeaderFooter();
        $result = $siteHeaderFooter->updateFooterConditions($conditions);

        $status = $result['success'] ? 200 : 400;
        return new \WP_REST_Response($result, $status);
    }

    // ========================================
    // Gutenberg Block Operations
    // ========================================

    /**
     * The block types the editor knows (EWB #668): the server registry merged with a block.json/JS scan of the
     * active plugins and themes and the editor snapshot, with schema_status / verify_in_editor per block and
     * a `schema` completeness block (Gutenberg\BlockSchema).
     */
    public function getGutenbergBlockTypes(\WP_REST_Request $request): \WP_REST_Response
    {
        $category = $request->get_param('category');
        $search = $request->get_param('search');
        $args = [];
        foreach (['name', 'include_children', 'detail', 'limit', 'offset'] as $key) {
            $value = $request->get_param($key);
            if ($value !== null) {
                $args[$key] = $value;
            }
        }

        if (\WPOS\SiteMcp\Tools\GutenbergAliases::active()) {
            return $this->gutenbergShim($request, 'GET /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/block-types', static fn (\WPOS\GutenbergEngine\Engine $e, string $label): array
                => \WPOS\SiteMcp\Tools\GutenbergAliases::mergedBlockTypes($e, is_string($category) ? $category : null, is_string($search) ? $search : null, $label, $args));
        }

        return new \WP_REST_Response(\WPOS\Gutenberg\BlockSchema::listBlockTypes([
            'category' => is_string($category) ? $category : null,
            'search' => is_string($search) ? $search : null,
        ] + $args), 200);
    }

    /**
     * Store the block editor's wp.blocks.getBlockTypes() snapshot (EWB #668 passive capture).
     */
    public function captureBlockSchema(\WP_REST_Request $request): \WP_REST_Response
    {
        [$status, $body] = \WPOS\Gutenberg\BlockSchemaCapture::ingest($request->get_json_params(), strlen((string) $request->get_body()));
        return new \WP_REST_Response($body, $status);
    }

    /**
     * Check blocks (a stored post, or blocks/content as a dry run) against the merged schema, and against the
     * block editor when its verdict is available (EWB #668, Gutenberg\BlockValidation).
     */
    public function validateGutenbergBlocks(\WP_REST_Request $request): \WP_REST_Response
    {
        $id = (int) $request->get_param('id');
        $blocks = $request->get_param('blocks');
        $content = $request->get_param('content');

        if ($id > 0) {
            $post = get_post($id);
            $denied = $this->blockPostDenied($post, $request, false);
            if ($denied !== null) {
                return $denied;
            }
            $markup = (string) $post->post_content;
        } elseif (is_array($blocks)) {
            $processed = [];
            foreach ($blocks as $block) {
                if (is_string($block)) {
                    $processed = array_merge($processed, \WPOS\Gutenberg\BlockSerializer::parse($block));
                } elseif (is_array($block)) {
                    $processed[] = $this->processBlockForSave($block);
                }
            }
            // Serialised exactly as gutenberg_set_page_blocks would write them.
            $markup = \WPOS\Gutenberg\BlockSerializer::serialize($processed);
        } elseif (is_string($content)) {
            $markup = $content;
        } else {
            return new \WP_REST_Response(['success' => false, 'error' => 'Pass id (a stored post), blocks or content.'], 400);
        }
        if (strlen($markup) > 1048576) {
            return new \WP_REST_Response(['success' => false, 'error' => 'The content is larger than 1 MB.'], 413);
        }

        $editor = ['status' => $id > 0 ? 'not_available' : 'dry_run'];
        if (\WPOS\SiteMcp\Tools\GutenbergAliases::active()) {
            [$editor, $engineMarkup] = $this->engineBlockVerdict($request, $id > 0 ? $id : null, $markup);
            if ($engineMarkup !== null) {
                $markup = $engineMarkup;
            }
        }

        $schema = \WPOS\Gutenberg\BlockSchema::load(true);
        return new \WP_REST_Response(\WPOS\Gutenberg\BlockValidation::report(
            parse_blocks($markup),
            $schema['merged'],
            $editor,
            ['snapshot' => $schema['snapshot'], 'fingerprint' => substr($schema['fingerprint'], 0, 16)]
        ), 200);
    }

    /**
     * The Gutenberg Engine's editor verdict (gb_validate L2) for a stored post, issuing an editor job when it has
     * none; for a dry run, its structural (L0) problems only. Returns [editor, the markup the engine checked].
     *
     * @return array{0:array<string,mixed>,1:?string}
     */
    private function engineBlockVerdict(\WP_REST_Request $request, ?int $id, string $markup): array
    {
        $previous = get_current_user_id();
        $runAs = $this->engineUserId($request);
        $switch = $runAs > 0 && $runAs !== $previous;
        if ($switch) {
            wp_set_current_user($runAs);
        }
        try {
            $engine = new \WPOS\GutenbergEngine\Engine();
            if ($id === null) {
                $out = $engine->run('gb_validate', ['content' => $markup]);
                return [['status' => 'dry_run', 'problems' => (array) ($out['problems'] ?? [])], null];
            }
            $doc = \WPOS\SiteMcp\Tools\GutenbergAliases::doc($id);
            $read = $engine->run('gb_get', ['doc' => $doc, 'view' => 'markup']);
            $checked = is_string($read['markup'] ?? null) ? $read['markup'] : null;
            $out = $engine->run('gb_validate', ['doc' => $doc]);
            $l2 = (string) ($out['levels']['l2'] ?? 'skipped');
            $editor = ['status' => 'not_available', 'base_hash' => $out['base_hash'] ?? null, 'problems' => (array) ($out['problems'] ?? [])];
            if ($l2 === 'pass' || $l2 === 'fail') {
                $editor['status'] = $l2;
                $editor['invalid'] = [];
                foreach ($editor['problems'] as $p) {
                    if (is_array($p) && ($p['level'] ?? null) === 'l2' && isset($p['path'])) {
                        $editor['invalid'][(string) $p['path']] = (string) ($p['message'] ?? '');
                    }
                }
                return [$editor, $checked];
            }
            try {
                $job = $engine->run('gb_validate', ['doc' => $doc, 'mode' => 'editor']);
                $editor['status'] = isset($job['runtime']) ? 'queued' : 'not_available';
            } catch (\WPOS\GutenbergEngine\EngineError $e) {
                $editor['status'] = 'unavailable';
                $editor['reason'] = $e->errorCode();
            }
            return [$editor, $checked];
        } catch (\WPOS\GutenbergEngine\EngineError $e) {
            return [['status' => 'unavailable', 'reason' => $e->errorCode()], null];
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * block_lints and validation for a legacy Gutenberg write response (EWB #668). Never refuses; a lint
     * failure is reported, not raised.
     *
     * @param list<array<string,mixed>> $blocks
     * @return array<string,mixed>
     */
    private function blockWriteReport(array $blocks, int $postId): array
    {
        try {
            $schema = \WPOS\Gutenberg\BlockSchema::load(false);
            return \WPOS\Gutenberg\BlockLint::writeReport($blocks, $schema['merged'], $postId);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Capability callback for the verified actor recorded by checkPermission.
     * An API-key call with no acting user is the fully trusted site owner
     * connection and a request-token call carries no identity; both are allowed
     * here, as elsewhere (the route spec already ran for a resolved user).
     */
    private function blockCapabilityCheck(\WP_REST_Request $request): callable
    {
        // The actor checkPermission verified, never the raw headers: a cookie
        // caller is the logged-in user; a valid MCP key is its resolved acting
        // user (or null = the key's own fully trusted owner session).
        $user = $request->get_attributes()[self::ACTOR_ATTR] ?? null;
        if (!$user instanceof \WP_User) {
            return static fn(string $cap, int $postId): bool => true;
        }

        return static fn(string $cap, int $postId): bool => user_can($user, $cap, $postId);
    }

    /** True when the type is edited with the block editor (not a classic-editor type). */
    private function supportsBlockEditor(string $type): bool
    {
        if (!post_type_supports($type, 'editor')) {
            return false;
        }
        if (!function_exists('use_block_editor_for_post_type')) {
            $file = ABSPATH . 'wp-admin/includes/post.php';
            if (is_readable($file)) {
                require_once $file;
            }
        }

        return function_exists('use_block_editor_for_post_type') ? (bool) use_block_editor_for_post_type($type) : true;
    }

    /**
     * Shared guard for the Gutenberg block routes: the post must exist, be of
     * an editable post type (post, page or a public custom type; never templates,
     * synced patterns or the Elementor library),
     * match the optional post_type argument, and the current user must hold
     * that type's own edit_post capability (the route spec requires edit_post for reads too).
     * Returns the refusal response, or null when the caller may proceed.
     */
    private function blockPostDenied($post, \WP_REST_Request $request, bool $write): ?\WP_REST_Response
    {
        $typeObject = $post ? get_post_type_object($post->post_type) : null;
        $requested = $request->get_param('post_type');
        $verdict = \WPOS\Gutenberg\BlockPostResolver::check(
            $post ?: null,
            $typeObject ?: null,
            is_string($requested) ? $requested : null,
            $write,
            // The route spec (ActionCapabilities::ATTR) already required the
            // type's edit_post for reads and writes alike; this re-checks per post
            // for the verified actor (see recordActor / ACTOR_ATTR).
            $this->blockCapabilityCheck($request),
            $typeObject ? $this->supportsBlockEditor($post->post_type) : null
        );
        if ($verdict['ok']) {
            return null;
        }

        return new \WP_REST_Response(['success' => false, 'error' => $verdict['error']], $verdict['status']);
    }

    /**
     * Get page content as structured blocks.
     */
    public function getPageBlocks(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('id');
        $page = get_post($pageId);

        $denied = $this->blockPostDenied($page, $request, false);
        if ($denied !== null) {
            return $denied;
        }

        if (\WPOS\SiteMcp\Tools\GutenbergAliases::active()) {
            return $this->gutenbergShim($request, 'GET /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks', static fn (\WPOS\GutenbergEngine\Engine $e, string $label): array
                => \WPOS\SiteMcp\Tools\GutenbergAliases::pageBlocks($e, $pageId, $label));
        }

        $content = $page->post_content;
        $blocks = \WPOS\Gutenberg\BlockSerializer::parse($content);

        return new \WP_REST_Response([
            'success' => true,
            'page_id' => $pageId,
            'post_id' => $pageId,
            'post_type' => $page->post_type,
            'post_status' => $page->post_status,
            'page_title' => $page->post_title,
            'post_title' => $page->post_title,
            'blocks' => $blocks,
            'total' => count($blocks),
        ], 200);
    }

    /**
     * Set page content from blocks array.
     */
    public function setPageBlocks(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $page = get_post($pageId);
        $denied = $this->blockPostDenied($page, $request, true);
        if ($denied !== null) {
            return $denied;
        }

        $blocks = $body['blocks'] ?? [];

        if (\WPOS\SiteMcp\Tools\GutenbergAliases::active() && is_array($blocks)) {
            return $this->gutenbergShim($request, 'PUT /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks', static fn (\WPOS\GutenbergEngine\Engine $e, string $label): array
                => \WPOS\SiteMcp\Tools\GutenbergAliases::setBlocks($e, $pageId, $blocks, $label));
        }

        if (!is_array($blocks)) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => 'Blocks must be an array',
            ], 400);
        }

        // Process blocks - generate innerHTML if not provided
        $processedBlocks = [];
        foreach ($blocks as $block) {
            $processedBlocks[] = $this->processBlockForSave($block);
        }

        // Serialize blocks to post content
        $content = \WPOS\Gutenberg\BlockSerializer::serialize($processedBlocks);

        $refused = $this->refuseUnfaithfulBlockWrite($processedBlocks, $content);
        if ($refused !== null) {
            return $refused;
        }

        // wp_update_post() runs wp_unslash() on its input. Without wp_slash(),
        // \uXXXX escapes inside block-attribute JSON (em-dashes, inner quotes,
        // angle brackets) lose their leading backslash and corrupt the block
        // comment, breaking the parser for every block after the first.
        $result = wp_update_post(wp_slash([
            'ID' => $pageId,
            'post_content' => $content,
        ]), true);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $result->get_error_message(),
            ], 500);
        }

        return new \WP_REST_Response(\WPOS\Security\ContentWriteReport::annotate([
            'success' => true,
            'page_id' => $pageId,
            'post_id' => $pageId,
            'post_type' => $page->post_type,
            'post_status' => $page->post_status,
            'blocks_count' => count($processedBlocks),
            'preview_url' => get_permalink($pageId),
            'edit_url' => get_edit_post_link($pageId, 'raw'),
        ] + $this->blockWriteReport(parse_blocks($content), $pageId), $pageId, $content), 200);
    }

    /**
     * Add a single block to a page.
     */
    public function addPageBlock(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('id');
        $body = $request->get_json_params();

        $page = get_post($pageId);
        $denied = $this->blockPostDenied($page, $request, true);
        if ($denied !== null) {
            return $denied;
        }

        $newBlock = $body['block'] ?? null;
        $position = $body['position'] ?? 'end';

        if (\WPOS\SiteMcp\Tools\GutenbergAliases::active() && (is_array($newBlock) && isset($newBlock['blockName']) || is_string($newBlock) && trim($newBlock) !== '')) {
            return $this->gutenbergShim($request, 'POST /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks', static fn (\WPOS\GutenbergEngine\Engine $e, string $label): array
                => \WPOS\SiteMcp\Tools\GutenbergAliases::addBlock($e, $pageId, $newBlock, $position, $label));
        }

        if (!$newBlock || !isset($newBlock['blockName'])) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => 'Block with blockName is required',
            ], 400);
        }

        // Parse existing content
        $blocks = \WPOS\Gutenberg\BlockSerializer::parse($page->post_content);

        // Process the new block
        $processedBlock = $this->processBlockForSave($newBlock);

        // Insert at position
        $blocks = \WPOS\Gutenberg\BlockSerializer::insertBlock($blocks, $processedBlock, $position);

        // Serialize and save (see setPageBlocks for wp_slash rationale).
        $content = \WPOS\Gutenberg\BlockSerializer::serialize($blocks);

        $refused = $this->refuseUnfaithfulBlockWrite($blocks, $content);
        if ($refused !== null) {
            return $refused;
        }

        $result = wp_update_post(wp_slash([
            'ID' => $pageId,
            'post_content' => $content,
        ]), true);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $result->get_error_message(),
            ], 500);
        }

        return new \WP_REST_Response(\WPOS\Security\ContentWriteReport::annotate([
            'success' => true,
            'page_id' => $pageId,
            'post_id' => $pageId,
            'post_type' => $page->post_type,
            'post_status' => $page->post_status,
            'block_index' => $position === 'start' ? 0 : (is_numeric($position) ? (int)$position : count($blocks) - 1),
            'blocks_count' => count($blocks),
            'preview_url' => get_permalink($pageId),
        ] + $this->blockWriteReport(parse_blocks($content), $pageId), $pageId, $content), 200);
    }

    /**
     * Remove a block from a page by index.
     */
    public function removePageBlock(\WP_REST_Request $request): \WP_REST_Response
    {
        $pageId = (int) $request->get_param('id');
        $index = (int) $request->get_param('index');

        $page = get_post($pageId);
        $denied = $this->blockPostDenied($page, $request, true);
        if ($denied !== null) {
            return $denied;
        }

        if (\WPOS\SiteMcp\Tools\GutenbergAliases::active()) {
            return $this->gutenbergShim($request, 'DELETE /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks/{index}', static fn (\WPOS\GutenbergEngine\Engine $e, string $label): array
                => \WPOS\SiteMcp\Tools\GutenbergAliases::removeBlock($e, $pageId, $index, $label));
        }

        // Parse existing content
        $blocks = \WPOS\Gutenberg\BlockSerializer::parse($page->post_content);

        if ($index < 0 || $index >= count($blocks)) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => 'Block index out of range',
            ], 400);
        }

        // Remove the block
        $blocks = \WPOS\Gutenberg\BlockSerializer::removeBlock($blocks, $index);

        // Serialize and save (see setPageBlocks for wp_slash rationale).
        $content = \WPOS\Gutenberg\BlockSerializer::serialize($blocks);

        $refused = $this->refuseUnfaithfulBlockWrite($blocks, $content);
        if ($refused !== null) {
            return $refused;
        }

        $result = wp_update_post(wp_slash([
            'ID' => $pageId,
            'post_content' => $content,
        ]), true);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $result->get_error_message(),
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'page_id' => $pageId,
            'post_id' => $pageId,
            'post_type' => $page->post_type,
            'post_status' => $page->post_status,
            'removed_index' => $index,
            'blocks_count' => count($blocks),
            'preview_url' => get_permalink($pageId),
        ], 200);
    }

    /**
     * The legacy block routes as shims onto the Gutenberg Engine while its flag is on
     * (spec/gutenberg-engine/09 §3): the call runs as the route's verified actor (else the site-MCP run-as
     * administrator, as the el legacy routes do), answers the legacy shape plus the engine's document
     * fields and gb_deprecated naming the replacement; an engine refusal is {success:false, error, code,
     * engine_error} with the envelope's status. blockPostDenied() has already run (09 §3 keeps
     * BlockPostResolver's refusals for these routes).
     *
     * @param \Closure(\WPOS\GutenbergEngine\Engine, string): array<string,mixed> $call
     */
    private function gutenbergShim(\WP_REST_Request $request, string $label, \Closure $call): \WP_REST_Response
    {
        $previous = get_current_user_id();
        $runAs = $this->engineUserId($request);
        $switch = $runAs > 0 && $runAs !== $previous;
        if ($switch) {
            wp_set_current_user($runAs);
        }
        try {
            return new \WP_REST_Response($call(new \WPOS\GutenbergEngine\Engine(), $label), 200);
        } catch (\WPOS\GutenbergEngine\EngineError $e) {
            return new \WP_REST_Response([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => $e->errorCode(),
                'engine_error' => $e->envelope(),
            ], $e->status());
        } finally {
            if ($switch) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * Process a block for saving - generate innerHTML if needed.
     *
     * @param array $block Block definition from API
     * @return array Processed block ready for serialization
     */
    private function processBlockForSave(array $block): array {
        $blockName = $block['blockName'] ?? '';
        $attrs = $block['attrs'] ?? [];
        $innerHTML = $block['innerHTML'] ?? '';
        $innerBlocks = $block['innerBlocks'] ?? [];
        $content = $block['content'] ?? ''; // Optional text content

        // FAILSAFE: Sanitize EWB widget block names
        // Convert underscores to hyphens (wpos/simple_hero → wpos/simple-hero);
        // a pre-rename namespace from an older client is written as wpos/.
        $widgetSlug = \WPOS\Gutenberg\BlockNames::slugOf((string) $blockName);
        if ($widgetSlug !== null) {
            // Convert underscores to hyphens to match WordPress block registration
            $blockName = \WPOS\Gutenberg\BlockNames::NS . '/' . str_replace('_', '-', $widgetSlug);
        }

        // If innerHTML is not provided but content is, generate it
        if (empty($innerHTML) && !empty($content)) {
            $innerHTML = \WPOS\Gutenberg\BlockSerializer::generateInnerHTML($blockName, $attrs, $content);
        } elseif (empty($innerHTML) && empty($innerBlocks)) {
            // For blocks without content, generate default innerHTML
            $innerHTML = \WPOS\Gutenberg\BlockSerializer::generateInnerHTML($blockName, $attrs, '');
        }

        // Process inner blocks recursively
        $processedInnerBlocks = [];
        foreach ($innerBlocks as $innerBlock) {
            $processedInnerBlocks[] = $this->processBlockForSave($innerBlock);
        }

        $processed = [
            'blockName' => $blockName,
            'attrs' => $attrs,
            'innerHTML' => $innerHTML,
            'innerBlocks' => $processedInnerBlocks,
        ];
        // Kept from a read (GET …/blocks) so the serialiser knows where the
        // children sit inside the container's HTML (BlockSerializer::mergeInnerContent).
        if (isset($block['innerContent']) && is_array($block['innerContent'])) {
            $processed['innerContent'] = $block['innerContent'];
        }

        return $processed;
    }

    /**
     * Refuse a block write whose markup would not parse back to the blocks it
     * was built from (BlockSerializer::structureMismatch). Nothing is saved:
     * a page left as it was beats a page with blocks moved, merged or lost.
     */
    private function refuseUnfaithfulBlockWrite(array $blocks, string $content): ?\WP_REST_Response {
        $mismatch = \WPOS\Gutenberg\BlockSerializer::structureMismatch($blocks, $content);
        if ($mismatch === null) {
            return null;
        }

        return new \WP_REST_Response([
            'success' => false,
            'code' => 'block_structure_mismatch',
            'error' => 'Nothing was saved: the markup for these blocks would not read back as the same blocks (' . $mismatch . '). '
                . 'Usually an innerHTML contains block comment delimiters (<!-- wp:… -->); send nested blocks as innerBlocks instead.',
        ], 422);
    }
}
