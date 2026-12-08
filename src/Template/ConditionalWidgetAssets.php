<?php
/**
 * The widget utility sheet and the Wireframe Kit only on pages that use them
 * (PG-016, PG-017).
 *
 * Both were printed, render-blocking, on every front-end page: the compiled
 * Tailwind utilities (`wpos-tailwind`, ~260 KB) and the Wireframe Kit
 * (`wpos-wireframe`, ~23 KB), although on a typical site no page uses
 * a single class from either.
 *
 * How it decides. The plugin still enqueues both handles where it always did,
 * so dependencies, order and other plugins' `style_loader_tag` filters are
 * untouched. On a front-end page view the tag WordPress prints for either
 * handle is swapped for a placeholder; a page output buffer then looks at the
 * finished HTML once and puts the real tag back only if the page uses the
 * sheet:
 *
 *  - utilities: a class attribute (or a string in a widget's own inline
 *    script, which may add classes at run time) names a class the utility
 *    sheet defines. The class list is read from the sheet itself and cached.
 *  - wireframe: a class `wf` or `wf-*` (the kit's namespace), other than the
 *    `wf-container` family, which is in the always-on layout sheet.
 *
 * Reading the finished page rather than tracking widget renders means a
 * widget served from a builder's element cache, a shortcode, raw HTML the
 * agent wrote into a block, or a late (footer) enqueue are all seen the same
 * way. A class that merely looks like a utility (a theme's `hidden`) loads
 * the sheet: the fail-safe direction is the old behaviour.
 *
 * The layout containers both sheets used to carry are in
 * assets/frontend/css/widget-layout.css, a dependency of both handles, so it
 * is printed wherever either handle is enqueued, used or not.
 *
 * Editors, previews, wp-admin, REST and anything else that is not a plain
 * front-end page view get both sheets exactly as before.
 *
 * Switches, per asset (`widget_utilities`, `wireframe`):
 *  - option `wpos_frontend_assets`: ['widget_utilities' => 'auto'|'always'|'off', ...]
 *  - filter `wpos/assets/frontend_mode` ($mode, $asset)
 * `auto` (default) as above; `always` prints it on every page as before
 * (back-compat); `off` never prints it on front-end page views.
 *
 * @package WPOS\Template
 */

declare(strict_types=1);

namespace WPOS\Template;

defined('ABSPATH') || exit;

final class ConditionalWidgetAssets
{
    public const OPTION = 'wpos_frontend_assets';

    public const UTILITIES = 'widget_utilities';
    public const WIREFRAME = 'wireframe';

    public const MODE_AUTO   = 'auto';
    public const MODE_ALWAYS = 'always';
    public const MODE_OFF    = 'off';

    public const LAYOUT_HANDLE    = 'wpos-widget-layout';
    public const UTILITIES_HANDLE = 'wpos-tailwind';
    public const WIREFRAME_HANDLE = 'wpos-wireframe';

    /**
     * Pre-rename style handle => current handle. A widget saved with a
     * dependency on the old handle still resolves: each old handle is
     * registered as an empty style depending on the new one (old-name aliases).
     */
    public const LEGACY_HANDLES = [
        'wpcursor-ewb-widget-layout' => self::LAYOUT_HANDLE,
        'wpcursor-tailwind'          => self::UTILITIES_HANDLE,
        'wpcursor-ewb-wireframe'     => self::WIREFRAME_HANDLE,
        'wpcursor-ewb-frontend'      => 'wpos-frontend',
        'wpcursor-ewb-fonts'         => 'wpos-fonts',
    ];

    /** Style handle => asset key. */
    private const HANDLES = [
        self::UTILITIES_HANDLE => self::UTILITIES,
        self::WIREFRAME_HANDLE => self::WIREFRAME,
    ];

    private const INDEX_TRANSIENT = 'wpos_util_class_idx_';

    /**
     * The utility sheet's class index, generated at build time next to the
     * sheet (scripts/build-widget-class-index.php, run by `npm run
     * build:widget-css`) so opcache serves it: no file parse and no database
     * read on a page view.
     */
    public const INDEX_FILE = 'assets/frontend/css/widget-utilities.classes.php';

    /** Whether this request is a front-end page view (modes apply). */
    private static bool $pageView = false;

    /** Whether the page buffer is running (auto mode can hold tags back). */
    private static bool $active = false;

    /** @var array<string, string> asset => mode, fixed for the request */
    private static array $modes = [];

    /** @var array<string, string> handle => the real tag held back */
    private static array $held = [];

    /** @var array<string, true>|null */
    private static ?array $utilityClasses = null;

    /** Whether utilityClasses() already answered in this request (null included). */
    private static bool $utilityClassesKnown = false;

    public static function register(): void
    {
        // Same point as WidgetAssetDedupe: after anything that redirects and exits.
        add_action('template_redirect', [self::class, 'maybeStart'], 1000);
        // Last, so the tag held back is the one every other filter produced.
        add_filter('style_loader_tag', [self::class, 'filterTag'], PHP_INT_MAX, 2);

        foreach (['wp_enqueue_scripts', 'admin_enqueue_scripts', 'elementor/editor/after_enqueue_styles', 'elementor/preview/enqueue_styles'] as $hook) {
            add_action($hook, [self::class, 'registerLegacyHandles'], 1);
        }
    }

    /** Register each pre-rename handle as an alias of its new handle. */
    public static function registerLegacyHandles(): void
    {
        foreach (self::LEGACY_HANDLES as $old => $new) {
            if (!wp_style_is($old, 'registered')) {
                wp_register_style($old, false, [$new], defined('WPOS_VERSION') ? WPOS_VERSION : false);
            }
        }
    }

    /**
     * Fix the modes for a front-end page view and, if either asset is on
     * `auto`, start the page buffer that decides.
     */
    public static function maybeStart(): void
    {
        if (self::$pageView || !WidgetAssetDedupe::isFrontEndPageView()) {
            return;
        }

        self::$pageView = true;
        self::$modes    = [];
        foreach (self::HANDLES as $asset) {
            self::$modes[$asset] = self::mode($asset);
        }

        if (in_array(self::MODE_AUTO, self::$modes, true)) {
            self::$active = ob_start([self::class, 'bufferCallback']);
        }
    }

    /**
     * The mode for one asset: option, then filter; anything unknown is `auto`.
     */
    public static function mode(string $asset): string
    {
        $option = get_option(self::OPTION, []);
        $mode   = is_array($option) && isset($option[$asset]) && is_string($option[$asset])
            ? strtolower(trim($option[$asset]))
            : self::MODE_AUTO;

        /**
         * How a WPOS front-end stylesheet is loaded on public pages.
         *
         * @param string $mode  'auto' (only where used), 'always' (every page,
         *                      as before PG-016/017) or 'off' (never).
         * @param string $asset 'widget_utilities' or 'wireframe'.
         */
        $mode = apply_filters('wpos/assets/frontend_mode', $mode, $asset);

        return in_array($mode, [self::MODE_AUTO, self::MODE_ALWAYS, self::MODE_OFF], true) ? $mode : self::MODE_AUTO;
    }

    /**
     * `style_loader_tag`: on a front-end page view, drop (off) or hold back
     * (auto) the tag of a conditional sheet.
     */
    public static function filterTag($tag, $handle)
    {
        if (!self::$pageView || !is_string($tag) || !is_string($handle) || !isset(self::HANDLES[$handle])) {
            return $tag;
        }

        $mode = self::$modes[self::HANDLES[$handle]] ?? self::MODE_AUTO;
        if ($mode === self::MODE_OFF) {
            return '';
        }
        if ($mode === self::MODE_ALWAYS || !self::$active) {
            return $tag;
        }

        self::$held[$handle] = $tag;
        return self::placeholder($handle);
    }

    /**
     * The output-buffer callback. Decides only on a page that arrives whole;
     * a chunk flushed early (a theme calling ob_flush()) gets its held tags
     * back unchanged, since the rest of the page has not been seen.
     */
    public static function bufferCallback(string $chunk, int $phase): string
    {
        $whole = ($phase & PHP_OUTPUT_HANDLER_START) && ($phase & PHP_OUTPUT_HANDLER_FINAL);
        return self::resolve($chunk, (bool) $whole);
    }

    /**
     * Replace each held tag's placeholder with the tag (sheet used, or no
     * decision possible) or with nothing (sheet unused).
     */
    public static function resolve(string $html, bool $decide = true): string
    {
        if (self::$held === []) {
            return $html;
        }

        $used = null;
        foreach (self::$held as $handle => $tag) {
            $placeholder = self::placeholder($handle);
            if (!str_contains($html, $placeholder)) {
                continue;
            }
            if ($decide) {
                // An unknown index (null) keeps the utility sheet: fail safe.
                $used ??= self::usedAssets($html, self::utilityClasses());
                $keep = $used[self::HANDLES[$handle]];
            } else {
                $keep = true;
            }
            $html = str_replace($placeholder, $keep ? $tag : '', $html);
            unset(self::$held[$handle]);
        }

        return $html;
    }

    /**
     * Which conditional sheets the page uses.
     *
     * @param array<string, true>|null $utilityClasses class name => true; null
     *        when the sheet's classes are unknown, which keeps the sheet
     * @return array<string, bool> asset => used
     */
    public static function usedAssets(string $html, ?array $utilityClasses): array
    {
        // Cannot tell what the sheet defines: keep it (fail safe).
        $utilities = $utilityClasses === null || $utilityClasses === [];
        $utilityClasses ??= [];
        $wireframe = false;
        foreach (self::classTokens($html) as $token => $_) {
            $token = (string) $token;
            if (!$utilities && isset($utilityClasses[$token])) {
                $utilities = true;
            }
            if (!$wireframe && ($token === 'wf' || (str_starts_with($token, 'wf-') && !str_starts_with($token, 'wf-container')))) {
                $wireframe = true;
            }
            if ($utilities && $wireframe) {
                break;
            }
        }

        $used = [self::UTILITIES => $utilities, self::WIREFRAME => $wireframe];
        foreach ($used as $asset => $isUsed) {
            /**
             * Whether a page uses a conditional WPOS stylesheet. Return true to
             * print it on this page whatever the markup says.
             *
             * @param bool   $isUsed
             * @param string $asset 'widget_utilities' or 'wireframe'.
             */
            $used[$asset] = (bool) apply_filters('wpos/assets/page_uses', $isUsed, $asset);
        }

        return $used;
    }

    /**
     * Every class name the page's markup can apply: the tokens of each class
     * attribute, plus the whitespace-separated words of each string literal in
     * a widget's own inline script (widgets add classes at run time).
     *
     * @return array<string, true>
     */
    public static function classTokens(string $html): array
    {
        $tokens = [];
        $add = static function (string $value) use (&$tokens): void {
            foreach (preg_split('/\s+/', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                $tokens[$token] = true;
            }
        };

        if (preg_match_all('/[\s"\'\/]class\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $add(($match[1] ?? '') . ' ' . ($match[2] ?? '') . ' ' . ($match[3] ?? ''));
            }
        }

        if (str_contains($html, 'data-ewb-widget') && preg_match_all('#<script\b[^>]*\bdata-ewb-widget=[^>]*>(.*?)</script>#is', $html, $scripts)) {
            foreach ($scripts[1] as $script) {
                if (preg_match_all('/(["\'`])((?:\\\\.|(?!\1)[^\\\\])*)\1/s', $script, $strings)) {
                    foreach ($strings[2] as $string) {
                        $add($string);
                    }
                }
            }
        }

        return $tokens;
    }

    /**
     * The class names a stylesheet defines, unescaped (`md\:flex` => `md:flex`).
     *
     * @return array<string, true>
     */
    public static function parseClassIndex(string $css): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $classes = [];
        // Only selector text: whatever sits directly before a `{`.
        if (preg_match_all('/([^{}]+)\{/', $css, $preludes)) {
            foreach ($preludes[1] as $prelude) {
                if (str_starts_with(ltrim($prelude), '@')) {
                    continue;
                }
                if (preg_match_all('/\.((?:\\\\.|[A-Za-z0-9_\-])+)/', $prelude, $names)) {
                    foreach ($names[1] as $name) {
                        $classes[(string) preg_replace('/\\\\(.)/', '$1', $name)] = true;
                    }
                }
            }
        }

        return $classes;
    }

    /**
     * The utility sheet's class names: from the build-time index file when it
     * matches the sheet (opcache-served), else parsed from the sheet once per
     * version and cached in an expiring transient. null when they cannot be
     * known (no sheet, unreadable, nothing parsed): callers keep the sheet.
     *
     * @return array<string, true>|null
     */
    public static function utilityClasses(): ?array
    {
        if (self::$utilityClassesKnown) {
            return self::$utilityClasses;
        }
        self::$utilityClassesKnown = true;

        $root = defined('WPOS_PATH') ? WPOS_PATH : dirname(__DIR__, 2) . '/';
        $file = $root . 'assets/frontend/css/widget-utilities.css';
        $size = @filesize($file);
        if ($size === false || $size === 0) {
            return self::$utilityClasses = null;
        }

        $built = self::builtIndex($root . self::INDEX_FILE, $file);
        if ($built !== null) {
            return self::$utilityClasses = $built;
        }

        $key    = self::INDEX_TRANSIENT . substr(md5((defined('WPOS_VERSION') ? WPOS_VERSION : '') . '|' . $size . '|' . (int) @filemtime($file)), 0, 12);
        $cached = get_transient($key);
        if (is_string($cached) && $cached !== '') {
            return self::$utilityClasses = array_fill_keys(explode("\n", $cached), true);
        }

        $css = @file_get_contents($file);
        $index = is_string($css) ? self::parseClassIndex($css) : [];
        if ($index === []) {
            // Nothing parsed: unknown, so keep the sheet. Remembered for this
            // request only; the next one tries again.
            return self::$utilityClasses = null;
        }
        set_transient($key, implode("\n", array_keys($index)), defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400);

        return self::$utilityClasses = $index;
    }

    /**
     * The build-time index, only when it was built from this exact sheet:
     * same size (cheap first check) and same SHA-1. Any mismatch returns null
     * and the caller parses the sheet itself; an unknown index keeps the sheet.
     *
     * @return array<string, true>|null
     */
    public static function builtIndex(string $indexFile, string $sheetFile): ?array
    {
        if (!is_file($indexFile)) {
            return null;
        }
        $data = include $indexFile;
        if (!is_array($data) || !is_array($data['classes'] ?? null) || $data['classes'] === []
            || (int) ($data['size'] ?? -1) !== (int) @filesize($sheetFile)
            || !is_string($data['sha1'] ?? null) || !hash_equals($data['sha1'], (string) @sha1_file($sheetFile))) {
            return null;
        }
        return $data['classes'];
    }

    /**
     * PHP source of the index file for a sheet (build time).
     */
    public static function indexFileSource(string $css): string
    {
        $classes = self::parseClassIndex($css);
        ksort($classes, SORT_STRING);
        $lines = [];
        foreach (array_keys($classes) as $class) {
            $lines[] = '        ' . var_export((string) $class, true) . ' => true,';
        }
        return "<?php\n"
            . "// Generated by scripts/build-widget-class-index.php from widget-utilities.css. Do not edit.\n"
            . "// ConditionalWidgetAssets uses it only while 'size' matches the sheet.\n"
            . "return [\n"
            . '    \'size\' => ' . strlen($css) . ",\n"
            . '    \'sha1\' => ' . var_export(sha1($css), true) . ",\n"
            . "    'classes' => [\n"
            . implode("\n", $lines) . "\n"
            . "    ],\n"
            . "];\n";
    }

    private static function placeholder(string $handle): string
    {
        return '<!--wpos-conditional-style:' . $handle . '-->';
    }

    /**
     * @internal For tests.
     *
     * @param array<string, string>    $modes asset => mode; empty to leave front-end mode off
     * @param array<string, true>|null $utilityClasses
     */
    public static function reset(array $modes = [], bool $active = false, ?array $utilityClasses = null): void
    {
        self::$pageView       = $modes !== [];
        self::$modes          = $modes;
        self::$active         = $active;
        self::$held           = [];
        self::$utilityClasses = $utilityClasses;
        self::$utilityClassesKnown = $utilityClasses !== null;
    }
}
