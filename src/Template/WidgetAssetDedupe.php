<?php
/**
 * A widget's CSS and JS printed once per page, not once per instance (PG-015).
 *
 * Every instance used to print its own `<style>` and `<script>`, scoped to its
 * instance id (`#{{ uc_id }} .card`). Nine instances of one widget printed nine
 * copies that differ only in that id: 82 KB of CSS on one wpos.ai page.
 *
 * Two halves:
 *
 *  - TemplateRenderer, while this is active, prints each block in a form that
 *    is the same for every instance with the same CSS/JS: the instance id in
 *    the CSS becomes `:is(#wpc-s-<hash>,.wpc-s-<hash>)` and the wrapper gets
 *    the class `wpc-s-<hash>`. `:is()` takes the specificity of its most
 *    specific argument, so the rule keeps the id-level specificity the
 *    `#<instance id>` selector had and still wins over theme CSS the same way.
 *    JS becomes a function defined under its hash plus a one-line call per
 *    instance, run at the same point in the page as before.
 *  - A front-end output buffer then drops every repeat of a block it has
 *    already seen (same hash AND same bytes) from the finished page.
 *
 * Why at output and not with a per-request "already printed" flag: Elementor's
 * element cache stores rendered widget HTML per document, and something
 * (an SEO plugin building a description, an excerpt) may render content that is
 * thrown away. A flag would leave a later instance, or a cached document,
 * without the only copy. Here every instance still carries its full CSS/JS;
 * only the finished page is deduplicated, so whatever ends up in it is complete.
 *
 * Not shared, printed per instance exactly as before: CSS that uses the
 * instance id in any other way (`#<id>-slider`, a keyframes name), JS that
 * mentions the id at all, markup that gives an inner element the same id, and
 * every render outside a buffered front-end page (REST test renders, AJAX,
 * page-builder editors and previews).
 *
 * @package WPOS\Template
 */

declare(strict_types=1);

namespace WPOS\Template;

defined('ABSPATH') || exit;

final class WidgetAssetDedupe
{
    /** Global the shared JS functions live under. */
    public const JS_REGISTRY = 'wpcEwbJs';

    private static bool $active = false;

    public static function register(): void
    {
        // Late: after anything that redirects and exits on template_redirect.
        add_action('template_redirect', [self::class, 'maybeStart'], 1000);
    }

    /**
     * Start the page buffer for a plain front-end page view.
     */
    public static function maybeStart(): void
    {
        if (self::$active || !self::isFrontEndPageView()) {
            return;
        }

        /**
         * Whether widget CSS/JS is printed once per page (PG-015). Return false
         * to print every instance's CSS and JS in full, as before.
         *
         * @param bool $enabled
         */
        if (!apply_filters('wpos/render/dedupe_widget_assets', true)) {
            return;
        }

        self::$active = ob_start([self::class, 'bufferCallback']);
    }

    /**
     * Whether renders should print the shared form (a buffer will dedupe them).
     */
    public static function isActive(): bool
    {
        return self::$active;
    }

    /**
     * @internal For maybeStart() and tests.
     */
    public static function setActive(bool $active): void
    {
        self::$active = $active;
    }

    /**
     * The CSS with every `#<instance id>` selector replaced by the shared
     * scope, and the hash that names it; null when the CSS uses the id in a way
     * that cannot be shared.
     *
     * @return array{hash: string, css: string}|null
     */
    public static function shareCss(string $css, string $widgetId, string $widgetName): ?array
    {
        if ($widgetId === '') {
            return null;
        }

        // `#id` not continued by an identifier character (`#id-slider` is another id).
        $pattern = '/#' . preg_quote($widgetId, '/') . '(?![A-Za-z0-9_\-\\\\\x80-\xFF])/';
        $total   = substr_count($css, $widgetId);
        $matched = preg_match_all($pattern, $css);
        if ($matched === false || $matched !== $total) {
            return null;
        }

        $placeholder = "\x00EWB_SCOPE\x00";
        $normalised  = (string) preg_replace($pattern, $placeholder, $css);
        $hash        = self::hash($widgetName, $normalised);

        return [
            'hash' => $hash,
            'css'  => str_replace($placeholder, ':is(#' . self::scopeClass($hash) . ',.' . self::scopeClass($hash) . ')', $normalised),
        ];
    }

    /**
     * The hash naming a widget's JS, or null when the JS mentions the instance
     * id (it is then specific to the instance and printed as before).
     */
    public static function shareJs(string $js, string $widgetId, string $widgetName): ?string
    {
        if ($widgetId === '' || str_contains($js, $widgetId)) {
            return null;
        }

        return self::hash($widgetName, $js);
    }

    /**
     * Whether rendered HTML gives an element other than the wrapper the
     * instance id: `#<id>` then matches it too, which a class cannot.
     */
    public static function htmlReusesId(string $html, string $widgetId): bool
    {
        return (bool) preg_match('/\bid\s*=\s*["\']?' . preg_quote($widgetId, '/') . '(?=["\'\s>])/i', $html);
    }

    public static function scopeClass(string $hash): string
    {
        return 'wpc-s-' . $hash;
    }

    /**
     * Drop every `<style data-ewb-css>` / `<script data-ewb-js>` block that
     * repeats one already in the page (same hash and the same bytes). A block
     * whose bytes differ from the first one with its hash is kept.
     */
    public static function dedupe(string $html): string
    {
        $seen = [];
        return self::dedupeInto($html, $seen);
    }

    /**
     * The output-buffer callback. What was seen carries over between the
     * chunks of one page (a theme that calls ob_flush() mid-page); a block cut
     * in two by such a flush is simply left alone.
     */
    public static function bufferCallback(string $chunk, int $phase): string
    {
        static $seen = [];
        if ($phase & PHP_OUTPUT_HANDLER_START) {
            $seen = [];
        }
        return self::dedupeInto($chunk, $seen);
    }

    /**
     * @param array<string, string> $seen
     */
    private static function dedupeInto(string $html, array &$seen): string
    {
        if (!str_contains($html, 'data-ewb-css=') && !str_contains($html, 'data-ewb-js=')) {
            return $html;
        }

        $result = preg_replace_callback(
            '#<(style|script)\b[^>]*?\bdata-ewb-(css|js)="([a-z0-9]{1,32})"[^>]*>.*?</\1>\n?#s',
            static function (array $m) use (&$seen): string {
                $key   = $m[2] . ':' . $m[3];
                $block = rtrim($m[0], "\n");
                if (!isset($seen[$key])) {
                    $seen[$key] = $block;
                    return $m[0];
                }
                return $seen[$key] === $block ? '' : $m[0];
            },
            $html
        );

        return is_string($result) ? $result : $html;
    }

    private static function hash(string $widgetName, string $content): string
    {
        return substr(md5($widgetName . "\n" . $content), 0, 12);
    }

    /**
     * A front-end page a visitor sees: not wp-admin, AJAX, REST, a feed, the
     * Customizer, or a page builder's editing frame (which re-renders single
     * widgets in place and must find each one's CSS next to it).
     * Also gates ConditionalWidgetAssets (PG-016/017).
     */
    public static function isFrontEndPageView(): bool
    {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || wp_is_json_request()) {
            return false;
        }
        if (is_feed() || is_robots() || (function_exists('is_customize_preview') && is_customize_preview())) {
            return false;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- presence checks only.
        foreach (['elementor-preview', 'et_fb', 'fl_builder', 'bricks', 'ct_builder', 'vc_editable', 'tve', 'brizy-edit-iframe'] as $param) {
            if (isset($_GET[$param])) {
                return false;
            }
        }
        // phpcs:enable

        return true;
    }
}
