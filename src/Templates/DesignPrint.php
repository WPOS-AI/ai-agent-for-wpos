<?php
/**
 * Prints the design an imported template page carries, on THAT page only.
 *
 * A template's widgets read their colours and fonts from custom properties (--color-primary, --font-heading ...) that the creator's site
 * defined for the whole site. The importer stores the creator's values on each page it creates (post meta _wpos_tpl_design) and this
 * prints them for that page: the properties scoped to the page's own builder wrapper (.elementor-{id}), so the buyer's header, footer, menus
 * and every other page keep the buyer's own settings; the Google Fonts stylesheets the template named; and an @font-face for each font
 * file that came with it. Everything is checked again before it is printed. Nothing is written to the site's options or global styles.
 *
 * @package WPOS
 */

namespace WPOS\Templates;

if (!defined('ABSPATH')) {
    exit;
}

final class DesignPrint {

    const META = '_wpos_tpl_design';

    public static function register(): void {
        add_action('wp_head', [self::class, 'print'], 6);
    }

    public static function print(): void {
        if (!is_singular()) {
            return;
        }
        $id = (int) get_queried_object_id();
        if ($id <= 0) {
            return;
        }
        $raw = get_post_meta($id, self::META, true);
        if (!is_string($raw) || $raw === '') {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() validates every token, URL and font field against strict patterns and only emits <link>/<style> markup.
        echo self::markup($id, json_decode($raw, true));
    }

    /**
     * The markup for one page: pure, so it can be tested.
     *
     * @param mixed $data {tokens, links, faces:[{family,style,weight,format,url}]}
     */
    public static function markup(int $postId, $data): string {
        if ($postId <= 0 || !is_array($data)) {
            return '';
        }
        $tokens = [];
        foreach ((array) ($data['tokens'] ?? []) as $name => $value) {
            $v = SnapshotPlan::tokenValue($value);
            if (is_string($name) && preg_match(SnapshotPlan::TOKEN_NAME, $name) === 1 && $v !== null && count($tokens) < SnapshotPlan::MAX_TOKENS) {
                $tokens[$name] = $v;
            }
        }
        $links = [];
        foreach ((array) ($data['links'] ?? []) as $link) {
            $ok = SnapshotPlan::googleFontLink($link);
            if ($ok !== null && count($links) < SnapshotPlan::MAX_FONT_LINKS) {
                $links[] = $ok;
            }
        }
        $faces = '';
        $count = 0;
        foreach ((array) ($data['faces'] ?? []) as $face) {
            if (!is_array($face) || $count >= SnapshotPlan::MAX_FONT_FILES) {
                continue;
            }
            $family = (string) ($face['family'] ?? '');
            $style  = (string) ($face['style'] ?? 'normal');
            $weight = (string) ($face['weight'] ?? '400');
            $format = strtolower((string) ($face['format'] ?? ''));
            $url    = (string) ($face['url'] ?? '');
            $css    = ['ttf' => 'truetype', 'otf' => 'opentype', 'woff' => 'woff', 'woff2' => 'woff2'];
            if (preg_match('/^[A-Za-z0-9 _-]{1,60}$/', $family) !== 1 || !in_array($style, ['normal', 'italic', 'oblique'], true)
                || preg_match('/^(?:[0-9]{3}(?: [0-9]{3})?|normal|bold)$/', $weight) !== 1 || !isset($css[$format])
                || preg_match('~^https?://[^\s"\'()<>\x5c]{1,500}$~', $url) !== 1) {
                continue;
            }
            // font-display: swap, so the text shows in the fallback font until the file is here (or for good if it never comes)
            $faces .= '@font-face{font-family:"' . $family . '";font-style:' . $style . ';font-weight:' . $weight . ';font-display:swap;src:url("' . $url . '") format("' . $css[$format] . '");}';
            $count++;
        }
        if (!$tokens && !$links && $faces === '') {
            return '';
        }
        $out = '';
        if ($links) {
            $out .= '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n" . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
            foreach ($links as $link) {
                // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Per-page template fonts printed from wp_head; URL validated by SnapshotPlan::googleFontLink() and HTML-escaped.
                $out .= '<link rel="stylesheet" href="' . htmlspecialchars($link, ENT_QUOTES) . '">' . "\n";
            }
        }
        $rule = '';
        foreach ($tokens as $name => $value) {
            $rule .= $name . ':' . $value . ';';
        }
        $out .= '<style id="wpos-tpl-design">' . $faces . ($rule !== '' ? '.elementor-' . $postId . '{' . $rule . '}' : '') . '</style>' . "\n";
        return $out;
    }
}
