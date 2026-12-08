<?php
namespace WPOS\BuilderBridge\Rest;

defined('ABSPATH') || exit;

use WPOS\BuilderBridge\Auth\ApiKeyAuth;
use WPOS\BuilderBridge\Bridge\BuilderDetector;
use WPOS\BuilderBridge\Bridge\DuplicateManager;

/**
 * Registers all /wp-json/wpcursor-bridge/v1/* REST endpoints.
 *
 * All routes require X-MCP-API-Key authentication (the same key as the plugin's other REST routes).
 */
class BridgeEndpoints {

    public static function register(): void {
        $ns   = \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1;
        $auth = [ ApiKeyAuth::class, 'permissionCallback' ];

        // Site info.
        register_rest_route( $ns, '/info', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ self::class, 'info' ],
            'permission_callback' => $auth,
        ] );

        // Posts list.
        register_rest_route( $ns, '/posts', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ self::class, 'listPosts' ],
            'permission_callback' => $auth,
        ] );

        // Builder detection for a post.
        register_rest_route( $ns, '/posts/(?P<id>\d+)/builder', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ self::class, 'detectBuilder' ],
            'permission_callback' => $auth,
        ] );

        // Read elements.
        register_rest_route( $ns, '/posts/(?P<id>\d+)/elements', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ self::class, 'readElements' ],
                'permission_callback' => $auth,
            ],
            // Full replace.
            [
                'methods'             => \WP_REST_Server::EDITABLE,  // PUT
                'callback'            => [ self::class, 'writeElements' ],
                'permission_callback' => $auth,
            ],
        ] );

        // Patch a single element.
        register_rest_route( $ns, '/posts/(?P<id>\d+)/elements/(?P<native_id>[^/]+)', [
            'methods'             => 'PATCH',
            'callback'            => [ self::class, 'patchElement' ],
            'permission_callback' => $auth,
        ] );

        // Initialize a blank page for a specific builder.
        register_rest_route( $ns, '/posts/(?P<id>\d+)/init', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ self::class, 'initBuilder' ],
            'permission_callback' => $auth,
        ] );

        // Backup management.
        register_rest_route( $ns, '/posts/(?P<id>\d+)/backup', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ self::class, 'createBackup' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( $ns, '/posts/(?P<id>\d+)/backups', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ self::class, 'listBackups' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( $ns, '/posts/(?P<id>\d+)/restore/(?P<backup_id>\d+)', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ self::class, 'restoreBackup' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( $ns, '/posts/(?P<id>\d+)/backups/(?P<backup_id>\d+)', [
            'methods'             => \WP_REST_Server::DELETABLE,
            'callback'            => [ self::class, 'deleteBackup' ],
            'permission_callback' => $auth,
        ] );

        // Page settings.
        register_rest_route( $ns, '/posts/(?P<id>\d+)/settings', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ self::class, 'getPageSettings' ],
                'permission_callback' => $auth,
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ self::class, 'setPageSettings' ],
                'permission_callback' => $auth,
            ],
        ] );

        // Global theme styles.
        register_rest_route( $ns, '/theme/styles', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ self::class, 'getThemeStyles' ],
            'permission_callback' => $auth,
        ] );

        // WPOS widgets available for Divi modules.
        register_rest_route( $ns, '/widgets', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [ self::class, 'listWposWidgets' ],
            'permission_callback' => $auth,
        ] );

        // Divi 4 Visual Builder server-render endpoint. Used by the
        // divi4-vb-modules.js bundle to fetch the HTML preview of a
        // wpc_* widget. Auth = WP nonce + edit_posts cap (admin-only,
        // browser-context) — NOT the MCP API key, because the call
        // originates from the admin user's logged-in session, not the
        // backend.
        register_rest_route( $ns, '/divi-render-module', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [ self::class, 'diviRenderModule' ],
            'permission_callback' => function () {
                return current_user_can( 'edit_posts' );
            },
        ] );
    }

    // ----------------------------------------------------------------
    // Handlers
    // ----------------------------------------------------------------

    public static function info( \WP_REST_Request $req ): \WP_REST_Response {
        return self::ok( [
            'builders'       => BuilderDetector::installedBuilders(),
            'schema_version' => '1.0',
            'plugin_version' => WPOS_VERSION,
            'site_url'       => get_site_url(),
            'rest_namespace' => \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1,
        ] );
    }

    public static function listPosts( \WP_REST_Request $req ): \WP_REST_Response {
        $postType = sanitize_text_field( $req->get_param( 'post_type' ) ?: 'page' );
        $perPage  = (int) ( $req->get_param( 'per_page' ) ?: 20 );
        $page     = (int) ( $req->get_param( 'page' ) ?: 1 );
        $search   = sanitize_text_field( $req->get_param( 'search' ) ?: '' );

        $args = [
            'post_type'      => $postType === 'any' ? [ 'page', 'post' ] : $postType,
            'post_status'    => 'any',
            'posts_per_page' => min( $perPage, 100 ),
            'paged'          => $page,
            's'              => $search,
            'orderby'        => 'modified',
            'order'          => 'DESC',
        ];

        $posts = get_posts( $args );

        $data = array_map( function ( \WP_Post $p ) {
            $adapter = BuilderDetector::forPost( $p->ID );
            return [
                'id'        => $p->ID,
                'title'     => $p->post_title,
                'url'       => get_permalink( $p->ID ),
                'edit_url'  => get_edit_post_link( $p->ID, 'raw' ),
                'status'    => $p->post_status,
                'post_type' => $p->post_type,
                'modified'  => $p->post_modified,
                'builder'   => $adapter ? $adapter->getSlug() : null,
            ];
        }, $posts );

        return self::ok( $data );
    }

    public static function detectBuilder( \WP_REST_Request $req ): \WP_REST_Response {
        $postId  = (int) $req->get_param( 'id' );
        $adapter = BuilderDetector::forPost( $postId );

        return self::ok( [
            'post_id'  => $postId,
            'builder'  => $adapter ? $adapter->getSlug() : null,
            'detected' => $adapter !== null,
        ] );
    }

    public static function readElements( \WP_REST_Request $req ): \WP_REST_Response {
        $postId  = (int) $req->get_param( 'id' );
        $adapter = BuilderDetector::forPost( $postId );

        if ( ! $adapter ) {
            return self::ok( [
                'post_id'       => $postId,
                'builder'       => null,
                'elements'      => [],
                'element_count' => 0,
                'message'       => 'No supported builder detected for this post.',
            ] );
        }

        $elements = $adapter->read( $postId );
        // Strip _raw_block from response (internal use only, too large).
        $elements = self::stripRawBlocks( $elements );

        return self::ok( [
            'post_id'       => $postId,
            'builder'       => $adapter->getSlug(),
            'elements'      => $elements,
            'element_count' => self::countElements( $elements ),
            'read_at'       => gmdate( 'c' ),
        ] );
    }

    public static function writeElements( \WP_REST_Request $req ): \WP_REST_Response {
        $postId = self::validatePostId( $req );
        if ( $postId instanceof \WP_REST_Response ) return $postId;

        $body = self::parseBody( $req );
        if ( $body === null ) {
            return self::error( 'wpcbridge_invalid_body', 'Request body must be a JSON object containing an "elements" array.', 422 );
        }

        // Coerce stringified-JSON elements (defensive — backend should
        // already normalize this, but never trust the network).
        $elements = self::coerceToArray( $body['elements'] ?? null );
        if ( $elements === null ) {
            return self::error(
                'wpcbridge_invalid_elements',
                '"elements" must be a JSON array (e.g. [{"type":"section",...}]). Received: ' . gettype( $body['elements'] ?? null ),
                422
            );
        }

        // `_raw_block` is the adapter's own record of a block it read, never
        // part of the request contract (responses strip it): a caller-supplied
        // one would be written back as it is (#410 follow-up review).
        $elements = self::withoutRawBlocks( $elements );

        $createBackup = array_key_exists( 'create_backup', $body ) ? (bool) $body['create_backup'] : true;

        $adapter = BuilderDetector::forPost( $postId );
        if ( ! $adapter ) {
            return self::error( 'wpcbridge_no_builder', 'No supported builder detected for this post.', 422 );
        }

        $backupInfo = null;
        if ( $createBackup ) {
            $backupResult = DuplicateManager::createBackup( $postId );
            if ( ! is_wp_error( $backupResult ) ) {
                $backupInfo = $backupResult;
            }
        }

        $result = $adapter->write( $postId, $elements );
        if ( is_wp_error( $result ) ) {
            return self::wpError( $result );
        }

        $response = [
            'success'       => true,
            'post_id'       => $postId,
            'builder'       => $adapter->getSlug(),
            'element_count' => self::countElements( $elements ),
        ];
        if ( $backupInfo ) {
            $response['backup_id']  = $backupInfo['backup_id'];
            $response['backup_url'] = $backupInfo['backup_url'];
        }

        return self::ok( $response );
    }

    public static function patchElement( \WP_REST_Request $req ): \WP_REST_Response {
        $postId = self::validatePostId( $req );
        if ( $postId instanceof \WP_REST_Response ) return $postId;

        $nativeId = urldecode( (string) $req->get_param( 'native_id' ) );
        if ( $nativeId === '' ) {
            return self::error( 'wpcbridge_invalid_native_id', 'native_id is required.', 400 );
        }

        $body = self::parseBody( $req );
        if ( $body === null ) {
            return self::error( 'wpcbridge_invalid_body', 'Request body must be a JSON object containing a "patch" object.', 422 );
        }

        $patch = self::coerceToArray( $body['patch'] ?? null );
        if ( $patch === null ) {
            return self::error(
                'wpcbridge_invalid_patch',
                '"patch" must be a JSON object of attributes to update. Received: ' . gettype( $body['patch'] ?? null ),
                422
            );
        }

        $adapter = BuilderDetector::forPost( $postId );
        if ( ! $adapter ) {
            return self::error( 'wpcbridge_no_builder', 'No supported builder detected for this post.', 422 );
        }

        $result = $adapter->updateElement( $postId, $nativeId, $patch );
        if ( is_wp_error( $result ) ) {
            return self::wpError( $result );
        }

        return self::ok( [
            'success'   => true,
            'post_id'   => $postId,
            'native_id' => $nativeId,
            'builder'   => $adapter->getSlug(),
        ] );
    }

    public static function initBuilder( \WP_REST_Request $req ): \WP_REST_Response {
        $postId = self::validatePostId( $req );
        if ( $postId instanceof \WP_REST_Response ) return $postId;

        // Accept both JSON-body and query-param forms. Defensively coerce
        // a stringified-JSON body so per-field access still works.
        $body = self::parseBody( $req ) ?? [];

        $builder      = sanitize_text_field( $body['builder']       ?? $req->get_param( 'builder' )       ?? 'divi4' );
        $pageTemplate = sanitize_text_field( $body['page_template'] ?? $req->get_param( 'page_template' ) ?? '' );

        $post = get_post( $postId );
        if ( ! $post ) {
            return self::error( 'wpcbridge_not_found', "Post {$postId} not found.", 404 );
        }

        if ( $builder === 'divi4' || $builder === 'divi' || $builder === 'divi5' ) {
            // Set the flag Divi checks to decide whether to render shortcodes.
            update_post_meta( $postId, '_et_pb_use_builder', 'on' );
            // Clear any old content reference so Divi starts fresh.
            update_post_meta( $postId, '_et_pb_old_content', '' );
        } else {
            return self::error( 'wpcbridge_unsupported', "Builder '{$builder}' does not support init via API. Supported: divi4, divi5.", 422 );
        }

        if ( ! empty( $pageTemplate ) ) {
            update_post_meta( $postId, '_wp_page_template', $pageTemplate );
        }

        return self::ok( [
            'success'       => true,
            'post_id'       => $postId,
            'builder'       => $builder === 'divi' ? 'divi4' : $builder,
            'page_template' => $pageTemplate ?: 'default',
            'message'       => "Post {$postId} initialized for {$builder}. Call divi_set_page_elements to write content.",
        ] );
    }

    public static function createBackup( \WP_REST_Request $req ): \WP_REST_Response {
        $postId = (int) $req->get_param( 'id' );
        $result = DuplicateManager::createBackup( $postId );
        if ( is_wp_error( $result ) ) {
            return self::wpError( $result );
        }
        return self::ok( $result );
    }

    public static function listBackups( \WP_REST_Request $req ): \WP_REST_Response {
        $postId = (int) $req->get_param( 'id' );
        return self::ok( DuplicateManager::listBackups( $postId ) );
    }

    public static function restoreBackup( \WP_REST_Request $req ): \WP_REST_Response {
        $postId   = (int) $req->get_param( 'id' );
        $backupId = (int) $req->get_param( 'backup_id' );
        $result   = DuplicateManager::restoreFromBackup( $postId, $backupId );
        if ( is_wp_error( $result ) ) {
            return self::wpError( $result );
        }
        return self::ok( [ 'success' => true, 'restored_from' => $backupId ] );
    }

    public static function deleteBackup( \WP_REST_Request $req ): \WP_REST_Response {
        $postId   = (int) $req->get_param( 'id' );
        $backupId = (int) $req->get_param( 'backup_id' );
        $result   = DuplicateManager::deleteBackup( $backupId, $postId );
        if ( is_wp_error( $result ) ) {
            return self::wpError( $result );
        }
        return self::ok( [ 'success' => true ] );
    }

    public static function getPageSettings( \WP_REST_Request $req ): \WP_REST_Response {
        $postId  = (int) $req->get_param( 'id' );
        $adapter = BuilderDetector::forPost( $postId );
        if ( ! $adapter ) {
            return self::error( 'wpcbridge_no_builder', 'No supported builder detected.', 422 );
        }
        return self::ok( $adapter->getPageSettings( $postId ) );
    }

    public static function setPageSettings( \WP_REST_Request $req ): \WP_REST_Response {
        $postId = self::validatePostId( $req );
        if ( $postId instanceof \WP_REST_Response ) return $postId;

        // The whole request body IS the settings object. Defensively coerce
        // — the body may itself be a JSON-encoded string of settings.
        $body = $req->get_json_params();
        $settings = self::coerceToArray( $body );
        if ( $settings === null ) {
            return self::error(
                'wpcbridge_invalid_settings',
                'Request body must be a JSON object of settings (e.g. {"page_template":"default","page_layout":"et_no_sidebar"}). Received: ' . gettype( $body ),
                422
            );
        }

        $adapter = BuilderDetector::forPost( $postId );
        if ( ! $adapter ) {
            return self::error( 'wpcbridge_no_builder', 'No supported builder detected.', 422 );
        }
        $result = $adapter->setPageSettings( $postId, $settings );
        if ( is_wp_error( $result ) ) {
            return self::wpError( $result );
        }
        return self::ok( [ 'success' => true, 'post_id' => $postId ] );
    }

    public static function getThemeStyles( \WP_REST_Request $req ): \WP_REST_Response {
        if ( ! class_exists( '\\WPOS\BuilderBridge\\Builders\\DiviAdapter' ) ) {
            return self::error( 'wpcbridge_no_divi', 'Divi adapter not available.', 422 );
        }
        return self::ok( \WPOS\BuilderBridge\Builders\DiviAdapter::getGlobalStyles() );
    }

    public static function listWposWidgets( \WP_REST_Request $req ): \WP_REST_Response {
        if ( ! class_exists( '\\WPOS\\Core\\Plugin' ) ) {
            return self::ok( [] );
        }

        try {
            $ewb  = \WPOS\Core\Plugin::instance();
            $repo = $ewb->get( \WPOS\Database\WidgetRepository::class );
        } catch ( \Throwable $e ) {
            return self::ok( [] );
        }

        $widgets = $repo->getAll();
        $data    = [];

        foreach ( $widgets as $definition ) {
            if ( ! $definition->isActive() ) {
                continue;
            }
            $data[] = [
                'id'       => $definition->getId(),
                'name'     => $definition->getName(),
                'title'    => $definition->getTitle(),
                'controls' => $definition->getControls(),
            ];
        }

        return self::ok( $data );
    }

    /**
     * Render a single wpc_* widget for the Divi 4 Visual Builder preview.
     *
     * Body: { slug: 'et_pb_wpc_<safeName>', attrs: {...} }
     * Returns: { html: '<div class="wpc-widget…">…</div>' }
     *
     * Called by divi4-vb-modules.js whenever Divi VB needs to (re)render
     * the live preview of a widget. We delegate to the same DiviModuleRenderer
     * the public site uses, so VB preview is byte-identical to public output.
     *
     * Auth is browser-context: nonce + edit_posts cap (registered above).
     * Soft-fail on any error so the VB stays usable even if a single
     * widget definition is missing or broken.
     */
    public static function diviRenderModule( \WP_REST_Request $req ): \WP_REST_Response {
        $params = $req->get_json_params() ?: [];
        $slug   = isset( $params['slug'] ) ? sanitize_text_field( $params['slug'] ) : '';
        $attrs  = isset( $params['attrs'] ) && is_array( $params['attrs'] ) ? $params['attrs'] : [];

        if ( $slug === '' || strncmp( $slug, 'et_pb_wpc_', 10 ) !== 0 ) {
            return self::ok( [ 'html' => '' ] );
        }

        if ( ! class_exists( '\\WPOS\\BuilderBridge\\Divi\\WposDiviModule' ) ) {
            return self::ok( [ 'html' => '' ] );
        }

        try {
            $definition = \WPOS\BuilderBridge\Divi\WposDiviModule::getWidgetConfig( $slug );
            if ( ! $definition ) {
                return self::ok( [ 'html' => '' ] );
            }
            $html = \WPOS\BuilderBridge\Divi\DiviModuleRenderer::render( $slug, $attrs, $definition, '' );
        } catch ( \Throwable $e ) {
            return self::ok( [ 'html' => '' ] );
        }

        return self::ok( [ 'html' => is_string( $html ) ? $html : '' ] );
    }

    // ----------------------------------------------------------------
    // Response helpers
    // ----------------------------------------------------------------

    private static function ok( mixed $data, int $status = 200 ): \WP_REST_Response {
        return new \WP_REST_Response( $data, $status );
    }

    private static function error( string $code, string $message, int $status = 400 ): \WP_REST_Response {
        return new \WP_REST_Response( [ 'code' => $code, 'message' => $message ], $status );
    }

    private static function wpError( \WP_Error $err ): \WP_REST_Response {
        $status = (int) ( $err->get_error_data()['status'] ?? 400 );
        return new \WP_REST_Response( [
            'code'    => $err->get_error_code(),
            'message' => $err->get_error_message(),
        ], $status );
    }

    // ----------------------------------------------------------------
    // Input-parsing helpers
    //
    // These keep PHP TypeError fatals from blowing up the request when
    // callers (especially LLM-driven ones) send malformed JSON or pass
    // structured args as strings. Bad input → clean WP_Error 4xx,
    // never a 500 with "There has been a critical error on this website."
    // ----------------------------------------------------------------

    /**
     * Parse the request body. Handles double-encoded JSON (where the body
     * itself is a JSON-encoded string of another JSON value) by attempting
     * one extra json_decode. Returns array on success, or null if the body
     * cannot be coerced to an array.
     */
    private static function parseBody( \WP_REST_Request $req ): ?array {
        $body = $req->get_json_params();
        if ( is_string( $body ) ) {
            $decoded = json_decode( $body, true );
            if ( is_array( $decoded ) ) {
                $body = $decoded;
            }
        }
        return is_array( $body ) ? $body : null;
    }

    /**
     * Coerce a value to an array. Handles the common case where a model
     * stringified a structured value (e.g. settings: '{"x":"y"}' instead
     * of settings: {x: "y"}). Returns null if the value can't be coerced.
     */
    private static function coerceToArray( mixed $value ): ?array {
        if ( is_array( $value ) ) {
            return $value;
        }
        if ( is_string( $value ) ) {
            $trimmed = trim( $value );
            if ( ( str_starts_with( $trimmed, '{' ) && str_ends_with( $trimmed, '}' ) )
                || ( str_starts_with( $trimmed, '[' ) && str_ends_with( $trimmed, ']' ) ) ) {
                $decoded = json_decode( $trimmed, true );
                if ( is_array( $decoded ) ) {
                    return $decoded;
                }
            }
        }
        return null;
    }

    /**
     * Validate a positive integer post id from the URL.
     */
    private static function validatePostId( \WP_REST_Request $req ): int|\WP_REST_Response {
        $postId = (int) $req->get_param( 'id' );
        if ( $postId <= 0 ) {
            return self::error( 'wpcbridge_invalid_post', 'Invalid or missing post id in URL.', 400 );
        }
        return $postId;
    }

    // ----------------------------------------------------------------
    // Element utilities
    // ----------------------------------------------------------------

    private static function stripRawBlocks( array $elements ): array {
        foreach ( $elements as &$el ) {
            unset( $el['_raw_block'] );
            if ( ! empty( $el['children'] ) ) {
                $el['children'] = self::stripRawBlocks( $el['children'] );
            }
        }
        return $elements;
    }

    /** stripRawBlocks() for caller input, where an element may not be an array. */
    private static function withoutRawBlocks( array $elements ): array {
        foreach ( $elements as $i => $el ) {
            if ( ! is_array( $el ) ) {
                continue;
            }
            unset( $el['_raw_block'] );
            if ( ! empty( $el['children'] ) && is_array( $el['children'] ) ) {
                $el['children'] = self::withoutRawBlocks( $el['children'] );
            }
            $elements[ $i ] = $el;
        }
        return $elements;
    }

    private static function countElements( array $elements ): int {
        $count = count( $elements );
        foreach ( $elements as $el ) {
            if ( ! empty( $el['children'] ) ) {
                $count += self::countElements( $el['children'] );
            }
        }
        return $count;
    }
}
