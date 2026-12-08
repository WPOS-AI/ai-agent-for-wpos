<?php
/**
 * The content checksum of a widget, as the file-sync tools compare it.
 *
 * One definition shared by GET /widgets/checksums and by the compare-and-swap
 * precondition of the write routes (expected_checksum), so the value a client
 * read is exactly the value the write is checked against.
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

class WidgetChecksum {

    /**
     * 16 hex chars of sha256 over the widget's content fields.
     *
     * Must byte-match the sync tool's JS JSON.stringify() over the same
     * fields: JS never escapes '/' or non-ASCII, so PHP must not either, or
     * every sync reports a spurious "remote changed" conflict.
     *
     * is_active is deliberately NOT hashed: it is publish state that file sync
     * never sends (WPOS backend CHECKSUM_ALGO 2).
     */
    public static function of(WidgetDefinition $widget): string {
        $templates = $widget->getTemplates();
        $config = $widget->getConfig();

        $content = json_encode([
            'name' => $widget->getName(),
            'title' => $widget->getTitle(),
            'icon' => $widget->getIcon(),
            'html_template' => $templates['html'] ?? '',
            'css_template' => $templates['css'] ?? '',
            'js_template' => $templates['js'] ?? '',
            'controls' => $config['controls'] ?? [],
            'data_source' => $config['data_source'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return substr(hash('sha256', (string) $content), 0, 16);
    }
}
