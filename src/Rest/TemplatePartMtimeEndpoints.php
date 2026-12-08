<?php
/**
 * Template-part file mtime REST endpoint.
 *
 * WP's REST controller for `wp_template_part` only populates the
 * `modified` field for user-customized parts (source: 'custom') —
 * theme- and plugin-shipped parts come back with `modified = false`,
 * because they live as files, not as DB rows. This endpoint exposes
 * the file mtime so the chat UI's page-picker dropdown can show a
 * real "39m ago"-style label on Globals rows the same way Pages do.
 *
 * @package WPOS
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WP_REST_Request;
use WP_REST_Response;

class TemplatePartMtimeEndpoints {
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;

    public function register(): void {
        register_rest_route(self::NAMESPACE, '/template-part-mtimes', [
            'methods' => 'GET',
            'callback' => [$this, 'getMtimes'],
            // Same capability gate as the WP_REST_Templates_Controller's
            // own read permission — anyone who can list template parts
            // through core REST can read these mtimes.
            'permission_callback' => static function (): bool {
                return current_user_can('edit_theme_options');
            },
        ]);
    }

    /**
     * Returns a map of `{theme}//{slug}` → unix mtime for every block
     * template-part file the active theme ships. Plugin-registered parts
     * are skipped — they don't have a discoverable on-disk path through
     * the public block-template APIs and would just complicate the
     * caller. Frontend already handles missing entries gracefully (the
     * row just shows no time, like a brand-new Page would).
     */
    public function getMtimes(WP_REST_Request $request): WP_REST_Response {
        $mtimes = [];

        if (function_exists('_get_block_templates_files')) {
            $files = _get_block_templates_files('wp_template_part');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (empty($file['theme']) || empty($file['slug']) || empty($file['path'])) {
                        continue;
                    }
                    if (!is_readable($file['path'])) {
                        continue;
                    }
                    $mt = @filemtime($file['path']);
                    if (!$mt) {
                        continue;
                    }
                    $mtimes[$file['theme'] . '//' . $file['slug']] = (int) $mt;
                }
            }
        }

        return new WP_REST_Response($mtimes);
    }
}
