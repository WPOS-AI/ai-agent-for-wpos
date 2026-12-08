<?php
/**
 * Theme Provider
 *
 * Injects theme CSS variables and custom styles into WordPress.
 * Frontend: per-page injection — only themes used by widgets on the page are output.
 * Admin/Editor: injects the active theme for editing context.
 *
 * @package WPOS\Theme
 */

namespace WPOS\Theme;

defined('ABSPATH') || exit;

/**
 * Provider class for theme CSS injection
 */
class ThemeProvider {

    /**
     * Theme repository instance
     */
    private ThemeRepository $repository;

    /**
     * Cached active theme
     */
    private ?array $activeTheme = null;

    /**
     * Theme IDs enqueued for the current page (collected during widget render)
     * @var array<int, true>
     */
    private array $enqueuedThemeIds = [];

    /**
     * Cached theme data by ID (avoids repeated DB lookups)
     * @var array<int, array|null>
     */
    private array $themeCache = [];

    /**
     * Whether frontend themes have been output
     */
    private bool $hasOutput = false;

    /**
     * ID of the theme whose custom_css was already printed globally in wp_head
     * (the active theme, by injectLegacyRootVariables). The footer pass skips
     * that theme's custom_css so the same rules are not printed twice (PG-018).
     */
    private ?int $globalCustomCssThemeId = null;

    /**
     * Writer for the cached front-end theme stylesheet (lazy).
     */
    private ?ThemeCssFile $cssFile = null;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = new ThemeRepository();
    }

    /**
     * Register hooks for theme injection
     */
    public function register(): void {
        // Frontend: inject active theme's legacy variables on :root AND custom_css globally
        // Priority 1 = early, matches old behavior so other styles can override
        add_action('wp_head', [$this, 'injectLegacyRootVariables'], 1);

        // Rewrite the cached theme stylesheet whenever a theme is saved (PG-018)
        add_action('wpos_themes_changed', [$this, 'regenerateCssFile']);

        // Frontend: output enqueued theme CSS at wp_footer (after all widgets have rendered)
        add_action('wp_footer', [$this, 'outputEnqueuedThemes'], 1);

        // Elementor editor: inject active theme for editing
        add_action('elementor/editor/after_enqueue_styles', [$this, 'injectActiveThemeForEditor']);

        // Gutenberg editor: inject active theme for editing
        add_action('enqueue_block_editor_assets', [$this, 'injectThemeCssForEditor']);

        // Admin pages — only inject CSS variables and tokens (NOT custom_css)
        add_action('admin_head', [$this, 'injectThemeCssAdmin'], 1);
    }

    // =========================================================================
    // Per-page theme enqueuing (called by TemplateRenderer / GutenbergRegistry)
    // =========================================================================

    /**
     * Mark a theme as needed for the current page.
     * Called during widget rendering when a widget has a theme_id.
     *
     * @param int $themeId Theme ID
     */
    public function enqueueThemeById(int $themeId): void {
        $this->enqueuedThemeIds[$themeId] = true;
    }

    /**
     * Output CSS for all themes enqueued during this page's widget rendering.
     * Hooked to wp_footer so it runs after all widgets have rendered.
     */
    public function outputEnqueuedThemes(): void {
        if ($this->hasOutput || empty($this->enqueuedThemeIds)) {
            return;
        }
        $this->hasOutput = true;

        $css = '';

        foreach (array_keys($this->enqueuedThemeIds) as $themeId) {
            $theme = $this->getThemeById($themeId);
            if (!$theme) {
                continue;
            }

            $slug = $this->normalizeSlug($theme['name'] ?? '');

            // 1. CSS variables (scoped to .wpc-theme-{slug} by ThemeRepository)
            //    If migration hasn't run yet, css_variables may still be old :root format.
            //    Detect and regenerate on-the-fly from tokens.
            if (!empty($theme['css_variables'])) {
                $cssVars = $theme['css_variables'];
                if (strpos($cssVars, '.wpc-theme-') === false && !empty($theme['tokens'])) {
                    // Old format detected — regenerate scoped variables from tokens
                    $cssVars = $this->generateScopedVariables($theme['tokens'], $slug);
                }
                $css .= $cssVars . "\n";
            }

            // 2. Tokens CSS (Tailwind @theme directives) is NOT printed here. An at-rule
            //    nested inside a class rule is invalid and browsers drop it, so the old
            //    `.wpc-theme-{slug} { @theme {…} }` wrapper never applied anything. The
            //    active theme's tokens_css is printed once, globally, in wp_head (PG-018).

            // 3. Custom CSS — scope inside .wpc-theme-{slug} to prevent global bleed.
            //    Skipped for the theme whose custom_css already went out globally in
            //    wp_head: the global copy already matches everything the scoped copy
            //    would, so printing both only duplicated every rule (PG-018).
            $resolvedThemeId = (int) ($theme['id'] ?? $themeId);
            if (!empty($theme['custom_css']) && $resolvedThemeId !== $this->globalCustomCssThemeId) {
                $css .= $this->scopeCustomCss($theme['custom_css'], $slug);
            }
        }

        if ($css !== '') {
            echo "<style id=\"wpc-theme-scoped\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $this->sanitizeCss($css);
            echo "\n</style>\n";
        }
    }

    // =========================================================================
    // Legacy backward compatibility — :root variables for unlinked widgets
    // =========================================================================

    /**
     * Inject active theme's legacy variables on :root for backward compatibility.
     *
     * Old widgets (created before the theme-linking system) use var(--color-primary),
     * var(--font-heading), etc. without being linked to a theme via theme_id. These
     * variables were previously injected globally on :root by the old ThemeProvider.
     *
     * This method preserves that behavior: the active theme's tokens are output on
     * :root so unlinked widgets continue to resolve their variables.
     *
     * When a widget IS linked to a theme, the .wpc-theme-{slug} scoped variables
     * take priority (higher specificity) over :root, so there's no conflict.
     *
     * Hooked to wp_head at priority 99 (after other styles, before footer).
     */
    public function injectLegacyRootVariables(): void {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return;
        }

        $parts = $this->frontendCssParts($theme);
        if ($parts['custom'] !== '' && isset($theme['id'])) {
            $this->globalCustomCssThemeId = (int) $theme['id'];
        }

        // Preferred: one cached, content-hashed stylesheet in uploads (PG-018).
        // Printed here, at wp_head priority 1, so it keeps the cascade position
        // the inline blocks had (before enqueued styles, which may override it).
        $url = $this->frontendCssFileUrl($parts);
        if ($url !== null) {
            // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Plugin-generated, content-hashed stylesheet printed at wp_head priority 1 to keep its cascade position ahead of enqueued styles (PG-018).
            echo '<link rel="stylesheet" id="wpc-theme-css" href="' . esc_url($url) . "\" media=\"all\" />\n";
            return;
        }

        // Fallback: inline, as before, when the file can't be written or served.

        // 1. CSS variables on :root (for unlinked widgets that use var(--color-primary) etc.)
        if ($parts['root'] !== '') {
            echo "<style id=\"wpc-theme-legacy-root\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $parts['root'];
            echo "\n</style>\n";
        }

        // 2. Whatever tokens_css holds besides its Tailwind @theme block (which
        //    browsers ignore) and the :root variables already printed above.
        if ($parts['tokens'] !== '') {
            echo "<style id=\"wpc-theme-tokens\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $parts['tokens'];
            echo "\n</style>\n";
        }

        // 3. Custom CSS — output globally (unscoped) for backward compatibility.
        //    Old sites rely on custom_css containing global selectors like body{}, h1{}, a{}.
        //    Scoping these inside .wpc-theme-{slug} breaks them.
        if ($parts['custom'] !== '') {
            echo "<style id=\"wpc-theme-custom\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $parts['custom'];
            echo "\n</style>\n";
        }
    }

    /**
     * Write the active theme's front-end CSS file and prune superseded ones.
     * Hooked to `wpos_themes_changed` (fired by ThemeRepository on
     * create/update/delete/activate) so the file exists before the next page
     * view. Pages also write it on demand if it is missing.
     */
    public function regenerateCssFile(): void {
        $this->activeTheme = null;
        $this->themeCache = [];
        $theme = $this->getActiveTheme();
        if (!$theme || !$this->cssFileEnabled()) {
            return;
        }
        $css = $this->combineFrontendCss($this->frontendCssParts($theme));
        if ($css !== '') {
            $this->cssFile()->regenerate($css);
        }
    }

    /**
     * The active theme's front-end CSS, sanitized, in output order.
     *
     * - root:   legacy `:root` variables for unlinked widgets (printed once);
     * - tokens: tokens_css minus its `@theme {…}` blocks, which are Tailwind
     *           build-time directives that browsers drop, and minus `:root`
     *           declarations identical to the ones in `root`. Usually empty;
     *           kept for anything else a theme put there (@font-face, rules);
     * - custom: the theme's custom_css, unscoped.
     *
     * @return array{root: string, tokens: string, custom: string}
     */
    public function frontendCssParts(array $theme): array {
        $root = !empty($theme['tokens']) && is_array($theme['tokens'])
            ? $this->sanitizeCss($this->generateLegacyRootCss($theme['tokens']))
            : '';
        $tokens = !empty($theme['tokens_css'])
            ? trim($this->sanitizeCss($this->stripBrowserIgnoredTokens((string) $theme['tokens_css'], $root)))
            : '';
        $custom = !empty($theme['custom_css']) ? $this->sanitizeCss((string) $theme['custom_css']) : '';

        return ['root' => $root, 'tokens' => $tokens, 'custom' => trim($custom) === '' ? '' : $custom];
    }

    /**
     * Join the parts into one stylesheet. @import is only valid at the top of
     * a stylesheet, so imports (theme font CDNs) are hoisted out of every part.
     */
    public function combineFrontendCss(array $parts): string {
        $imports = [];
        $bodies = [];
        foreach (['root', 'tokens', 'custom'] as $key) {
            $css = (string) ($parts[$key] ?? '');
            if ($css === '') {
                continue;
            }
            $css = preg_replace_callback(
                '/@import\s+(?:url\s*\([^)]*\)|"[^"]*"|\'[^\']*\')[^;]*;/i',
                function ($m) use (&$imports) {
                    $imports[] = $m[0];
                    return '';
                },
                $css
            );
            $css = trim((string) $css);
            if ($css !== '') {
                $bodies[] = $css;
            }
        }
        if ($bodies === [] && $imports === []) {
            return '';
        }
        $head = $imports === [] ? '' : implode("\n", array_unique($imports)) . "\n";
        $home = function_exists('home_url') ? (string) home_url('/') : '';
        return $this->absolutizeUrls($head . implode("\n\n", $bodies) . "\n", $home);
    }

    /**
     * Rewrite relative url(...) references to absolute ones against the site
     * home URL. Inline, they resolved against the page; in a file under
     * uploads they would resolve against that directory instead. Absolute,
     * protocol-relative, data:, and #fragment references are left alone;
     * root-relative ones get the home URL's origin.
     */
    public function absolutizeUrls(string $css, string $home): string {
        $parts = $home !== '' ? wp_parse_url($home) : false;
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $css;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $base = $origin . rtrim($parts['path'] ?? '', '/') . '/';

        return preg_replace_callback(
            '/url\(\s*([\'"]?)([^\'")]*)\1\s*\)/i',
            function ($m) use ($origin, $base) {
                $ref = trim($m[2]);
                if ($ref === '' || $ref[0] === '#' || str_starts_with($ref, '//')
                    || preg_match('/^[a-z][a-z0-9+.-]*:/i', $ref)) {
                    return $m[0];
                }
                $abs = $ref[0] === '/' ? $origin . $ref : $base . preg_replace('#^(\./)+#', '', $ref);
                return 'url(' . $m[1] . $abs . $m[1] . ')';
            },
            $css
        ) ?? $css;
    }

    /**
     * Remove what browsers ignore from tokens_css: `@theme {…}` blocks and
     * comments, plus `:root` declarations already present (same name and
     * value) in the legacy :root output, so variables are printed once.
     */
    private function stripBrowserIgnoredTokens(string $tokensCss, string $rootCss): string {
        $css = preg_replace('#/\*.*?\*/#s', '', $tokensCss) ?? $tokensCss;

        // Drop every @theme block, matching braces (it may contain nested
        // blocks such as @keyframes).
        $out = '';
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            $at = stripos($css, '@theme', $i);
            if ($at === false) {
                $out .= substr($css, $i);
                break;
            }
            $out .= substr($css, $i, $at - $i);
            if (!preg_match('/@theme\b[^{;]*\{/Ai', $css, $m, 0, $at)) {
                $out .= '@theme';
                $i = $at + 6;
                continue;
            }
            $depth = 1;
            $j = $at + strlen($m[0]);
            while ($j < $len && $depth > 0) {
                if ($css[$j] === '{') {
                    $depth++;
                } elseif ($css[$j] === '}') {
                    $depth--;
                }
                $j++;
            }
            $i = $j;
        }

        $known = [];
        if (preg_match_all('/(--[A-Za-z0-9_-]+)\s*:\s*([^;]*);/', $rootCss, $mm, PREG_SET_ORDER)) {
            foreach ($mm as [, $name, $value]) {
                $known[$name] = trim($value);
            }
        }
        $out = preg_replace_callback(
            '/(^|[}\s;]):root\s*\{([^{}]*)\}/',
            function ($m) use ($known) {
                $kept = [];
                foreach (explode(';', $m[2]) as $decl) {
                    $decl = trim($decl);
                    if ($decl === '') {
                        continue;
                    }
                    $pair = explode(':', $decl, 2);
                    $name = trim($pair[0]);
                    if (count($pair) === 2 && isset($known[$name]) && $known[$name] === trim($pair[1])) {
                        continue;
                    }
                    $kept[] = '  ' . $decl . ';';
                }
                return $kept === [] ? $m[1] : $m[1] . ":root {\n" . implode("\n", $kept) . "\n}";
            },
            $out
        ) ?? $out;

        return trim($out);
    }

    /**
     * URL of the cached stylesheet for these parts, or null to print inline.
     */
    private function frontendCssFileUrl(array $parts): ?string {
        if (!$this->cssFileEnabled()) {
            return null;
        }
        $css = $this->combineFrontendCss($parts);
        return $css === '' ? null : $this->cssFile()->url($css);
    }

    private function cssFileEnabled(): bool {
        /**
         * Filters whether the active theme's front-end CSS is served as a
         * cached file in uploads (true) or printed inline (false).
         */
        return (bool) (function_exists('apply_filters')
            ? apply_filters('wpos_theme_css_file', true)
            : true);
    }

    private function cssFile(): ThemeCssFile {
        if ($this->cssFile === null) {
            $this->cssFile = new ThemeCssFile();
        }
        return $this->cssFile;
    }

    // =========================================================================
    // Admin / Editor injection (unchanged behavior — inject active theme)
    // =========================================================================

    /**
     * Inject active theme CSS for Elementor editor.
     * Outputs both scoped vars AND legacy :root vars so all widgets work in editor.
     */
    public function injectActiveThemeForEditor(): void {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return;
        }

        // Output scoped variables (new format or old format — either works)
        $cssVars = $theme['css_variables'] ?? '';
        $slug = $this->normalizeSlug($theme['name'] ?? '');

        // If old format, regenerate scoped version
        if (!empty($cssVars) && strpos($cssVars, '.wpc-theme-') === false && !empty($theme['tokens'])) {
            $cssVars = $this->generateScopedVariables($theme['tokens'], $slug);
        }

        echo "<style id=\"wpc-theme-vars\">\n";
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
        echo $this->sanitizeCss($cssVars);
        echo "\n</style>\n";

        // Also output legacy :root vars for editor context (all widgets need them)
        if (!empty($theme['tokens'])) {
            echo "<style id=\"wpc-theme-legacy-editor\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $this->sanitizeCss($this->generateLegacyRootCss($theme['tokens']));
            echo "\n</style>\n";
        }

        if (!empty($theme['tokens_css'])) {
            echo "<style id=\"wpc-theme-tokens\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $this->sanitizeCss($theme['tokens_css']);
            echo "\n</style>\n";
        }

        if (!empty($theme['custom_css'])) {
            $slug = $this->normalizeSlug($theme['name'] ?? '');
            echo "<style id=\"wpc-theme-custom\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $this->sanitizeCss($this->scopeCustomCss($theme['custom_css'], $slug));
            echo "\n</style>\n";
        }
    }

    /**
     * Inject theme CSS for admin pages — variables and tokens ONLY.
     * Custom CSS is excluded because it often contains global selectors
     * that override WP admin styles.
     */
    public function injectThemeCssAdmin(): void {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return;
        }

        // Output legacy :root variables for admin context
        if (!empty($theme['tokens'])) {
            echo "<style id=\"wpc-theme-vars-admin\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $this->sanitizeCss($this->generateLegacyRootCss($theme['tokens']));
            echo "\n</style>\n";
        }

        if (!empty($theme['tokens_css'])) {
            echo "<style id=\"wpc-theme-tokens-admin\">\n";
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS inside a <style> element, already run through sanitizeCss() (tags, control chars, script protocols stripped); HTML-escaping would corrupt the CSS.
            echo $this->sanitizeCss($theme['tokens_css']);
            echo "\n</style>\n";
        }
    }

    /**
     * Inject theme CSS for Gutenberg block editor.
     */
    public function injectThemeCssForEditor(): void {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return;
        }

        $slug = $this->normalizeSlug($theme['name'] ?? '');
        $css = '';

        // Scoped variables (new format or regenerated from old)
        if (!empty($theme['css_variables'])) {
            $cssVars = $theme['css_variables'];
            if (strpos($cssVars, '.wpc-theme-') === false && !empty($theme['tokens'])) {
                $cssVars = $this->generateScopedVariables($theme['tokens'], $slug);
            }
            $css .= $cssVars . "\n";
        }

        // Legacy :root vars for editor (all widgets need these)
        if (!empty($theme['tokens'])) {
            $css .= $this->generateLegacyRootCss($theme['tokens']) . "\n";
        }

        if (!empty($theme['tokens_css'])) {
            $css .= $theme['tokens_css'] . "\n";
        }
        if (!empty($theme['custom_css'])) {
            $css .= $this->scopeCustomCss($theme['custom_css'], $slug) . "\n";
        }

        if (!empty($css)) {
            wp_add_inline_style('wp-block-editor', $this->sanitizeCss($css));
        }
    }

    // =========================================================================
    // Theme data access
    // =========================================================================

    /**
     * Get the active theme (cached)
     */
    public function getActiveTheme(): ?array {
        if ($this->activeTheme === null) {
            $this->activeTheme = $this->repository->getActive();
        }
        return $this->activeTheme;
    }

    /**
     * Get theme by ID (cached per request)
     */
    public function getThemeById(int $id): ?array {
        if (!isset($this->themeCache[$id])) {
            $this->themeCache[$id] = $this->repository->getById($id);
        }
        return $this->themeCache[$id];
    }

    public function hasActiveTheme(): bool {
        return $this->getActiveTheme() !== null;
    }

    /**
     * Get theme CSS for inline use (e.g., in widgets)
     */
    public function getThemeCss(): string {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return '';
        }

        $slug = $this->normalizeSlug($theme['name'] ?? '');
        $css = '';

        if (!empty($theme['css_variables'])) {
            $cssVars = $theme['css_variables'];
            if (strpos($cssVars, '.wpc-theme-') === false && !empty($theme['tokens'])) {
                $cssVars = $this->generateScopedVariables($theme['tokens'], $slug);
            }
            $css .= $cssVars . "\n";
        }
        if (!empty($theme['tokens_css'])) {
            $css .= $theme['tokens_css'] . "\n";
        }
        if (!empty($theme['custom_css'])) {
            $css .= $this->scopeCustomCss($theme['custom_css'], $slug) . "\n";
        }
        return $css;
    }

    /**
     * Get CSS variables only (for components that need just variables)
     */
    public function getCssVariables(): string {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return '';
        }
        $cssVars = $theme['css_variables'] ?? '';
        if (!empty($cssVars) && strpos($cssVars, '.wpc-theme-') === false && !empty($theme['tokens'])) {
            $slug = $this->normalizeSlug($theme['name'] ?? '');
            return $this->generateScopedVariables($theme['tokens'], $slug);
        }
        return $cssVars;
    }

    /**
     * Get specific token value
     */
    public function getToken(string $category, string $key, string $default = ''): string {
        $theme = $this->getActiveTheme();
        if (!$theme || empty($theme['tokens'][$category][$key])) {
            return $default;
        }
        return $theme['tokens'][$category][$key];
    }

    /**
     * Get all tokens for a category
     */
    public function getTokens(string $category): array {
        $theme = $this->getActiveTheme();
        if (!$theme || empty($theme['tokens'][$category])) {
            return [];
        }
        return $theme['tokens'][$category];
    }

    /**
     * Clear cached theme (call when theme changes)
     */
    public function clearCache(): void {
        $this->activeTheme = null;
        $this->themeCache = [];
        $this->hasOutput = false;
        $this->enqueuedThemeIds = [];
        $this->globalCustomCssThemeId = null;
    }

    /**
     * Get CSS variable reference for a token
     *
     * Example: getTokenVar('colors', 'primary') => 'var(--wpc-mytheme-color-primary)'
     */
    public function getTokenVar(string $category, string $key, string $themeSlug = ''): string {
        if ($themeSlug === '') {
            $theme = $this->getActiveTheme();
            $themeSlug = $theme['name'] ?? 'default';
        }
        $slug = $this->normalizeSlug($themeSlug);

        $prefix = match ($category) {
            'colors' => 'color',
            'fonts' => 'font',
            'spacing' => 'space',
            'radius' => 'radius',
            default => $category
        };

        return "var(--wpc-{$slug}-{$prefix}-{$key})";
    }

    /**
     * Generate inline style attribute from theme tokens
     */
    public function getInlineStyles(array $styles): string {
        $theme = $this->getActiveTheme();
        if (!$theme) {
            return '';
        }

        $parts = [];
        foreach ($styles as $property => $tokenPath) {
            [$category, $key] = explode('.', $tokenPath, 2);
            $value = $theme['tokens'][$category][$key] ?? null;
            if ($value) {
                $parts[] = "{$property}: {$value}";
            }
        }

        return implode('; ', $parts);
    }

    // =========================================================================
    // Internal helpers
    // =========================================================================

    /**
     * Generate legacy :root CSS variables from tokens.
     *
     * Produces: :root { --color-primary: #xxx; --font-heading: ...; }
     * Used for backward compatibility with unlinked widgets and editor context.
     *
     * @param array $tokens Theme tokens array
     * @return string CSS with :root variables
     */
    private function generateLegacyRootCss(array $tokens): string {
        $lines = [':root {'];

        $categories = [
            'colors' => 'color',
            'fonts'  => 'font',
            'spacing' => 'space',
            'radius' => 'radius',
        ];

        foreach ($categories as $category => $prefix) {
            if (!empty($tokens[$category])) {
                foreach ($tokens[$category] as $key => $value) {
                    $safeKey = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $key);
                    $safeValue = str_replace([';', '}', '{', "\n", "\r", '</'], '', (string) $value);
                    if ($safeKey !== '') {
                        $lines[] = "  --{$prefix}-{$safeKey}: {$safeValue};";
                    }
                }
            }
        }

        $lines[] = '}';
        return implode("\n", $lines);
    }

    /**
     * Generate scoped CSS variables from tokens on-the-fly.
     *
     * Used when a theme's css_variables column still has the old :root format
     * (migration hasn't run yet). Produces the same output as
     * ThemeRepository::generateCssVariables() with dual old+new format.
     *
     * @param array  $tokens Theme tokens array
     * @param string $slug   Normalized theme slug
     * @return string CSS with scoped variables
     */
    private function generateScopedVariables(array $tokens, string $slug): string {
        $lines = [".wpc-theme-{$slug} {"];

        $categories = [
            'colors' => 'color',
            'fonts'  => 'font',
            'spacing' => 'space',
            'radius' => 'radius',
        ];

        foreach ($categories as $category => $prefix) {
            if (!empty($tokens[$category])) {
                foreach ($tokens[$category] as $key => $value) {
                    $safeKey = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $key);
                    $safeValue = str_replace([';', '}', '{', "\n", "\r", '</'], '', (string) $value);
                    if ($safeKey !== '') {
                        $lines[] = "  --wpc-{$slug}-{$prefix}-{$safeKey}: {$safeValue};";
                        $lines[] = "  --{$prefix}-{$safeKey}: {$safeValue};";
                    }
                }
            }
        }

        $lines[] = '}';
        return implode("\n", $lines);
    }

    /**
     * Normalize a theme name to a CSS-safe slug.
     * Lowercase, underscores → hyphens, strip non-alphanumeric.
     */
    private function normalizeSlug(string $name): string {
        $slug = preg_replace('/[^a-z0-9\-]/', '', str_replace('_', '-', strtolower($name)));
        return $slug !== '' ? $slug : 'default';
    }

    /**
     * Scope custom CSS inside .wpc-theme-{slug} selector.
     *
     * Wraps each top-level rule block inside the theme scope so that
     * global selectors like `body`, `h1`, `p` only apply within widgets
     * that use this theme.
     *
     * @param string $css Raw custom CSS
     * @param string $slug Normalized theme slug
     * @return string Scoped CSS
     */
    private function scopeCustomCss(string $css, string $slug): string {
        $css = trim($css);
        if ($css === '') {
            return '';
        }

        // Simple approach: wrap entire custom_css block in the theme scope.
        // This works because widgets with this theme have .wpc-theme-{slug} on their wrapper,
        // so all descendant selectors will only match inside those widgets.
        //
        // Edge case: @media queries and @font-face are preserved at top level
        // by extracting them before wrapping.
        $atRules = '';
        $normalRules = $css;

        // Extract @font-face and @import blocks (they can't be nested)
        $normalRules = preg_replace_callback(
            '/(@font-face\s*\{[^}]*\}|@import\s+[^;]+;)/s',
            function ($match) use (&$atRules) {
                $atRules .= $match[0] . "\n";
                return '';
            },
            $normalRules
        );

        // Extract @media blocks (they CAN be scoped)
        $mediaBlocks = '';
        $normalRules = preg_replace_callback(
            '/@media\s*([^{]+)\{((?:[^{}]|\{[^{}]*\})*)\}/s',
            function ($match) use ($slug, &$mediaBlocks) {
                $mediaQuery = $match[1];
                $innerRules = trim($match[2]);
                if ($innerRules !== '') {
                    $mediaBlocks .= "@media {$mediaQuery}{\n  .wpc-theme-{$slug} {\n    {$innerRules}\n  }\n}\n";
                }
                return '';
            },
            $normalRules
        );

        $normalRules = trim($normalRules);
        $scoped = $atRules;

        if ($normalRules !== '') {
            $scoped .= ".wpc-theme-{$slug} {\n{$normalRules}\n}\n";
        }

        $scoped .= $mediaBlocks;

        return $scoped;
    }

    /**
     * Save-time advisory for theme CSS that loads Google Fonts by @import.
     *
     * sanitizeCss() still lets those imports through (existing sites depend on
     * them), but the caller is told to self-host: the request is
     * render-blocking and hands every visitor's IP to Google before any
     * consent, which EU sites can't rely on.
     *
     * @param mixed ...$cssBlocks Raw request values; non-strings are ignored.
     * @return string[] Empty when no CSS imports from fonts.googleapis.com.
     */
    public static function fontImportWarnings(...$cssBlocks): array {
        foreach ($cssBlocks as $css) {
            if (is_string($css) && preg_match('/@import\s+(?:url\s*\(\s*)?[\'"]?\s*(?:https?:)?\/\/fonts\.googleapis\.com\//i', $css)) {
                return [
                    'Theme CSS @imports Google Fonts (fonts.googleapis.com). It still loads, but it is render-blocking '
                    . 'and sends every visitor\'s IP to Google before consent (a GDPR risk for EU visitors). Prefer '
                    . 'self-hosting: upload the font files (WPOS stores them in the WordPress Fonts Library) or install '
                    . 'them from Appearance > Editor > Styles > Typography, then remove the @import.',
                ];
            }
        }
        return [];
    }

    /**
     * Sanitize CSS content
     */
    private function sanitizeCss(string $css): string {
        // Remove any HTML tags completely
        $css = wp_strip_all_tags($css);

        // Remove null bytes and other control characters
        $css = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $css);

        // Remove potential script injections
        $css = preg_replace('/<script[^>]*>.*?<\/script>/is', '', $css);

        // Remove javascript: protocol (various obfuscations)
        $css = preg_replace('/j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:/i', '', $css);

        // Remove vbscript: protocol
        $css = preg_replace('/vbscript\s*:/i', '', $css);

        // Remove data: URIs (can contain scripts) except safe image/font MIME
        // types used for CSS icons and web fonts — browsers never execute
        // script from a data: URI referenced as a CSS background/font (it's
        // loaded in image/font context, not document context), so allowing
        // image/* and font/* here doesn't reopen the XSS this guards against.
        $css = preg_replace_callback(
            '/data\s*:\s*([a-z0-9.+-]+\/[a-z0-9.+-]+)?[^;)}\s]*/i',
            function ($matches) {
                $mime = strtolower($matches[1] ?? '');
                if (preg_match('/^(image|font)\//', $mime)) {
                    return $matches[0];
                }
                return 'data:blocked';
            },
            $css
        );

        // Remove expression() (IE vulnerability)
        $css = preg_replace('/expression\s*\(/i', 'blocked(', $css);

        // Remove behavior: (IE vulnerability)
        $css = preg_replace('/behavior\s*:/i', 'blocked:', $css);

        // Remove -moz-binding (Firefox vulnerability)
        $css = preg_replace('/-moz-binding\s*:/i', 'blocked:', $css);

        // Allow @import from trusted font CDNs, block all others
        $trusted_font_domains = [
            'fonts.googleapis.com',
            'fonts.bunny.net',
            'use.typekit.net',
            'fonts.cdnfonts.com',
        ];
        $css = preg_replace_callback(
            '/@import\s+url\s*\(\s*[\'"]?(https?:\/\/[^\'")\s]+)[\'"]?\s*\)[^;]*;/i',
            function($matches) use ($trusted_font_domains) {
                $url = $matches[1];
                foreach ($trusted_font_domains as $domain) {
                    if (strpos($url, 'https://' . $domain . '/') === 0) {
                        return $matches[0];
                    }
                }
                return '/* import blocked: untrusted domain */';
            },
            $css
        );
        $css = preg_replace_callback(
            '/@import\s+[\'\"](https?:\/\/[^\'\"\s;]+)[\'\"][^;]*;/i',
            function($matches) use ($trusted_font_domains) {
                $url = $matches[1];
                foreach ($trusted_font_domains as $domain) {
                    if (strpos($url, 'https://' . $domain . '/') === 0) {
                        return $matches[0];
                    }
                }
                return '/* import blocked: untrusted domain */';
            },
            $css
        );
        $css = preg_replace('/@import\s+[^;]*;/i', '/* import blocked */', $css);

        // Remove @charset
        $css = preg_replace('/@charset\s+[^;]+;/i', '', $css);

        // Remove HTML comments
        $css = preg_replace('/<!--.*?-->/s', '', $css);
        $css = preg_replace('/<!-?-?/', '', $css);
        $css = preg_replace('/-?-?>/', '', $css);

        // Remove </style> tags that could break out
        $css = preg_replace('/<\/?\s*style[^>]*>/i', '', $css);

        return $css;
    }
}
