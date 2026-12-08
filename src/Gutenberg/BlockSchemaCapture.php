<?php
/**
 * Passive editor capture of the block schema (EWB #668, spec §4.3, phase 2).
 *
 * When an administrator opens the block editor and the stored snapshot is missing, stale or older than a week,
 * assets/gutenberg/js/schema-capture.js reads wp.blocks.getBlockTypes() (the types the editor actually uses:
 * JS registrations, server definitions merged client-wins, and blocks.registerBlockType filter additions such
 * as advgb's customStyle) and posts it to POST /wpcursor-ewb/v2/gutenberg/block-schema/capture (cookie and
 * X-WP-Nonce; manage_options). The editor needs no extra infrastructure.
 *
 * Enqueued at enqueue_block_editor_assets priority PHP_INT_MAX (after every plugin's editor scripts are
 * enqueued; wp-admin/edit-form-blocks.php:385 fires the action, 7.1.5) only when all hold:
 * - current_user_can( 'manage_options' );
 * - BlockSchema::needsCapture() (missing/stale/old snapshot, option wpos_block_schema_capture not "off");
 * - the screen is a post editor for a post type with show_in_rest (not the site editor or widgets screen).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockSchemaCapture
{
    public const HANDLE = 'wpos-block-schema-capture';
    public const ROUTE = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/block-schema/capture';

    public static function register(): void
    {
        add_action('enqueue_block_editor_assets', [self::class, 'enqueue'], PHP_INT_MAX);
    }

    public static function enqueue(): void
    {
        if (!function_exists('current_user_can') || !current_user_can('manage_options') || !defined('WPOS_URL')) {
            return;
        }
        $postType = self::editorPostType();
        if ($postType === null || !BlockSchema::needsCapture()) {
            return;
        }
        // The capture route needs a licence (WpEndpoints::checkPermission), and only the agent reads the
        // snapshot. Without one the POST is a guaranteed 402 on every editor load.
        if (!\WPOS\Chat\Security::hasValidLicense()) {
            return;
        }
        wp_enqueue_script(
            self::HANDLE,
            WPOS_URL . 'assets/gutenberg/js/schema-capture.js',
            ['wp-blocks', 'wp-dom-ready', 'wp-api-fetch', 'wp-data'],
            defined('WPOS_VERSION') ? WPOS_VERSION : null,
            true
        );
        $user = wp_get_current_user();
        wp_add_inline_script(self::HANDLE, 'window.wposBlockSchemaCapture = ' . wp_json_encode([
            'path' => self::ROUTE,
            'context' => [
                'post_type' => $postType,
                'locale' => get_locale(),
                'wp_version' => (string) ($GLOBALS['wp_version'] ?? ''),
                'role' => is_array($user->roles ?? null) && $user->roles !== [] ? (string) reset($user->roles) : '',
            ],
        ], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) . ';', 'before');
    }

    /** The post type of the post editor screen being loaded, or null (site editor, widgets, non-REST types). */
    private static function editorPostType(): ?string
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen instanceof \WP_Screen || $screen->base !== 'post' || !$screen->is_block_editor()) {
            return null;
        }
        $type = (string) $screen->post_type;
        return $type !== '' && in_array($type, get_post_types(['show_in_rest' => true]), true) ? $type : null;
    }

    /**
     * Store a capture from the editor (the REST handler's body). Returns [status, response body].
     *
     * @param mixed $body decoded JSON body
     * @return array{0:int,1:array<string,mixed>}
     */
    public static function ingest($body, int $rawBytes): array
    {
        if ($rawBytes > BlockSchema::MAX_BODY_BYTES) {
            return [413, ['success' => false, 'code' => 'too_large', 'error' => 'The block schema capture is larger than 3 MB.']];
        }
        if (!is_array($body) || !is_array($body['blocks'] ?? null) || $body['blocks'] === []) {
            return [400, ['success' => false, 'code' => 'invalid_capture', 'error' => 'blocks must be a non-empty array of block types.']];
        }
        $context = is_array($body['context'] ?? null) ? $body['context'] : [];
        $meta = BlockSchema::storeSnapshot($body['blocks'], $context, 'editor_visit');
        if (isset($meta['error'])) {
            return [413, ['success' => false, 'code' => (string) $meta['error'], 'error' => 'The block schema does not fit in 2 MB after trimming; nothing was replaced.']];
        }
        return [200, ['success' => true, 'block_count' => $meta['block_count'], 'captured_at' => $meta['captured_at'], 'trimmed' => $meta['trimmed'], 'dropped' => $meta['dropped']]];
    }
}
