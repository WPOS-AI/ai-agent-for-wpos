<?php
/**
 * Template Renderer
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use WPOS\Widget\WidgetDefinition;
use WPOS\DataSource\DataSourceRegistry;
use WPOS\VisualEditor\TemplateMapper;
use WPOS\VisualEditor\InstanceOverrideHandler;
use WPOS\Cache\CacheManager;
use WPOS\Diagnostics\ErrorTracker;
use WPOS\Diagnostics\ServerTiming;

/**
 * Renders widget templates (HTML, CSS, JS) using Twig
 */
class TemplateRenderer {

    /**
     * The body of the per-instance JS wrapper (wrapJavaScript()) after `widgetId` is
     * known, shared with the once-per-page form (sharedJavaScript()).
     */
    private const JS_WRAPPER_BODY = "  const widget = document.getElementById(widgetId);\n  \n  if (!widget) {\n    console.warn('EWB Widget element not found:', widgetId);\n    return;\n  }\n  \n  try {\n    __EWB_USER_JS__\n  } catch (error) {\n    console.error('EWB Widget Error [' + widgetId + ']:', error);\n    \n    // Show error in widget if debug mode enabled\n    if (widget.dataset.debug === 'true') {\n      const errorDiv = document.createElement('div');\n      errorDiv.className = 'ewb-error';\n      errorDiv.style.cssText = 'background: #fee; border: 1px solid #fcc; padding: 10px; margin: 10px; color: #c33; font-family: monospace; font-size: 12px;';\n      errorDiv.textContent = 'JavaScript Error: ' + error.message;\n      widget.appendChild(errorDiv);\n    }\n  }\n";

    /**
     * Twig engine instance
     */
    private TwigEngine $twig;

    /**
     * Data source registry
     */
    private DataSourceRegistry $dataSourceRegistry;

    /**
     * Template mapper for visual editor
     */
    private ?TemplateMapper $templateMapper = null;

    /**
     * Instance override handler for visual editor
     */
    private ?InstanceOverrideHandler $overrideHandler = null;

    /**
     * Error handler for rendering errors
     */
    private ?ErrorHandler $errorHandler = null;

    /**
     * Cache manager for Layer 3 (Control CSS)
     */
    private ?CacheManager $cacheManager = null;

    /**
     * Error tracker for logging rendering errors
     */
    private ?ErrorTracker $errorTracker = null;

    /**
     * Theme slug cache: theme_id => normalized slug
     */
    private static array $themeSlugCache = [];

    /**
     * What went wrong in the most recent render() call, or null when it
     * rendered. The output is not evidence either way: which markup an error
     * becomes depends on who is looking (editor, admin, visitor), so callers
     * that must know (the agent's test-render) ask here.
     *
     * @var array{type:string,message:string}|null
     */
    private ?array $lastError = null;

    /**
     * @return array{type:string,message:string}|null
     */
    public function getLastError(): ?array {
        return $this->lastError;
    }

    /**
     * Constructor
     *
     * @param TwigEngine $twig Twig engine
     * @param DataSourceRegistry $dataSourceRegistry Data source registry
     */
    public function __construct(TwigEngine $twig, DataSourceRegistry $dataSourceRegistry) {
        $this->twig = $twig;
        $this->dataSourceRegistry = $dataSourceRegistry;
        $this->errorHandler = new ErrorHandler();
        $this->errorTracker = new ErrorTracker();
    }

    /**
     * Set the template mapper for visual editor support
     *
     * @param TemplateMapper $mapper Template mapper instance
     */
    public function setTemplateMapper(TemplateMapper $mapper): void {
        $this->templateMapper = $mapper;
    }

    /**
     * Set the instance override handler for visual editor support
     *
     * @param InstanceOverrideHandler $handler Override handler instance
     */
    public function setOverrideHandler(InstanceOverrideHandler $handler): void {
        $this->overrideHandler = $handler;
    }

    /**
     * Render a widget
     *
     * @param WidgetDefinition $definition Widget definition
     * @param array $settings Widget settings
     * @param array $items Data source items
     * @param string|null $widgetId Unique widget ID
     * @param array|null $pagination Pagination data from data source
     * @return string Rendered output
     */
    public function render(WidgetDefinition $definition, array $settings, array $items = [], ?string $widgetId = null, ?array $pagination = null): string {
        // PG-020: timed as the "widget" Server-Timing phase (no-op unless armed).
        return ServerTiming::measure('widget', fn() => $this->renderWidget($definition, $settings, $items, $widgetId, $pagination));
    }

    /**
     * render() without the timing wrapper.
     */
    private function renderWidget(WidgetDefinition $definition, array $settings, array $items, ?string $widgetId, ?array $pagination): string {
        $this->lastError = null;

        // Generate unique ID if not provided
        if ($widgetId === null) {
            $widgetId = 'ewb_' . uniqid();
        }

        // Ensure ID starts with a letter for valid CSS selectors
        // CSS identifiers cannot start with a digit
        if (preg_match('/^[0-9]/', $widgetId)) {
            $widgetId = 'e' . $widgetId;
        }

        // Initialize render attribute manager
        $attributeManager = new RenderAttributeManager();
        $attributeManager->initializeWidgetAttributes($widgetId, $settings);

        // Set attribute manager on Twig extensions
        $this->twig->setAttributeManager($attributeManager);

        // Fields a data source serves as HTML print as (sanitised) markup; see markHtmlFields().
        $items = $this->markHtmlFields($definition, $settings, $items);

        // Build template parameters
        $params = $this->buildParams($settings, $items, $widgetId, $pagination);

        // Output is escaped automatically (TwigEngine). A control declared rich text (wysiwyg) is the one kind
        // of value that is meant to print as markup: it prints sanitised, as wp_kses_post would leave it.
        $params['settings'] = OutputEscaper::richTextSettings($definition->getControls(), $params['settings']);

        // url/image/media values read as a URL string AND as ['url' => …] (X7)
        $params['settings'] = UrlSetting::wrapSettings($params['settings'], $definition->getControls());

        // The attribute manager is reachable from templates through the Twig
        // extensions (setAttributeManager above). It is deliberately NOT put in
        // $params: nothing reads it there, and an object in the params is dumped
        // by the ?ewb_debug panel and handed to every render-params filter.

        /**
         * Filter the render parameters before template processing
         *
         * @param array $params The parameters
         * @param string $widget_name The widget name
         * @param array $settings The widget settings
         */
        $params = apply_filters('wpos/render/params', $params, $definition->getName(), $settings);

        // Get templates
        $htmlTemplate = $definition->getHtmlTemplate();
        $cssTemplate = $definition->getCssTemplate();
        $jsTemplate = $definition->getJsTemplate();

        /**
         * Filter templates before rendering
         */
        $htmlTemplate = apply_filters('wpos/template/html', $htmlTemplate, $definition->getName());
        $cssTemplate = apply_filters('wpos/template/css', $cssTemplate, $definition->getName());
        $jsTemplate = apply_filters('wpos/template/js', $jsTemplate, $definition->getName());

        // Render templates individually with specific error context
        $rendered = [
            'html' => '',
            'css' => '',
            'js' => ''
        ];

        // Render HTML template
        try {
            $rendered['html'] = $this->twig->renderMultiple(['html' => $htmlTemplate], $params)['html'];
        } catch (\Exception $e) {
            // Log error to tracker
            $this->errorTracker->logError(
                $definition->getId(),
                'rendering',
                'HTML Template Error: ' . $e->getMessage(),
                json_encode(['widget_name' => $definition->getName(), 'template_type' => 'HTML', 'trace' => $e->getTraceAsString()])
            );

            $this->lastError = ['type' => 'HTML Template Error', 'message' => $e->getMessage()];

            return $this->errorHandler->renderError(
                'HTML Template Error',
                $e,
                $widgetId,
                ['widget_name' => $definition->getName(), 'template_type' => 'HTML']
            );
        }

        // Render CSS template
        try {
            $rendered['css'] = $this->twig->renderMultiple(['css' => $cssTemplate], $params)['css'];
        } catch (\Exception $e) {
            // Log error to tracker
            $this->errorTracker->logError(
                $definition->getId(),
                'rendering',
                'CSS Template Error: ' . $e->getMessage(),
                json_encode(['widget_name' => $definition->getName(), 'template_type' => 'CSS', 'trace' => $e->getTraceAsString()])
            );

            $this->lastError = ['type' => 'CSS Template Error', 'message' => $e->getMessage()];

            return $this->errorHandler->renderError(
                'CSS Template Error',
                $e,
                $widgetId,
                ['widget_name' => $definition->getName(), 'template_type' => 'CSS']
            );
        }

        // Render JS template
        try {
            $rendered['js'] = $this->twig->renderMultiple(['js' => $jsTemplate], $params)['js'];
        } catch (\Exception $e) {
            // Log error to tracker
            $this->errorTracker->logError(
                $definition->getId(),
                'rendering',
                'JavaScript Template Error: ' . $e->getMessage(),
                json_encode(['widget_name' => $definition->getName(), 'template_type' => 'JavaScript', 'trace' => $e->getTraceAsString()])
            );

            $this->lastError = ['type' => 'JavaScript Template Error', 'message' => $e->getMessage()];

            return $this->errorHandler->renderError(
                'JavaScript Template Error',
                $e,
                $widgetId,
                ['widget_name' => $definition->getName(), 'template_type' => 'JavaScript']
            );
        }

        return $this->assembleOutput(
            $rendered,
            $widgetId,
            $definition->getName(),
            $params,
            $settings,
            $htmlTemplate,
            $definition->getId(),
            $definition
        );
    }

    /**
     * Build template parameters
     *
     * @param array $settings Widget settings
     * @param array $items Data source items
     * @param string $widgetId Widget ID
     * @param array|null $pagination Pagination data
     * @return array
     */
    private function buildParams(array $settings, array $items, string $widgetId, ?array $pagination = null): array {
        // Build params array with settings wrapped
        $params = [
            'settings' => $settings,  // Wrap settings so templates can use {{ settings.field }}
        ];

        // Add widget system variables
        $params['uc_id'] = $widgetId;
        $params['uc_num_items'] = count($items);

        // Add items
        $params['items'] = $items;

        // Add first/last item shortcuts
        $params['first_item'] = !empty($items) ? $items[0] : null;
        $params['last_item'] = !empty($items) ? end($items) : null;

        // Add pagination data if available
        if ($pagination !== null) {
            $params['pagination'] = $pagination;
        } else {
            $params['pagination'] = null;
        }

        // Add WordPress variables
        $params['site_url'] = site_url();
        $params['home_url'] = home_url();
        $params['theme_url'] = get_stylesheet_directory_uri();
        $params['plugin_url'] = WPOS_URL;

        // Add current user info
        $current_user = wp_get_current_user();
        if ($current_user->ID > 0) {
            $params['current_user'] = [
                'id' => $current_user->ID,
                'login' => $current_user->user_login,
                'email' => $current_user->user_email,
                'display_name' => $current_user->display_name,
                'first_name' => $current_user->first_name,
                'last_name' => $current_user->last_name,
                'avatar_url' => get_avatar_url($current_user->ID),
            ];
            $params['is_logged_in'] = true;
        } else {
            $params['current_user'] = null;
            $params['is_logged_in'] = false;
        }

        // Add current post info if available
        global $post;
        if ($post instanceof \WP_Post) {
            $params['current_post'] = [
                'id' => $post->ID,
                'title' => get_the_title($post),
                'url' => get_permalink($post),
                'type' => $post->post_type,
                'date' => $post->post_date,
                'author' => get_the_author_meta('display_name', $post->post_author),
            ];
        } else {
            $params['current_post'] = null;
        }

        // Add environment info
        $params['is_editor'] = $this->isElementorEditor();
        $params['is_preview'] = $this->isPreview();
        $params['is_admin'] = is_admin();

        // Add date/time helpers
        $params['current_date'] = current_time('Y-m-d');
        $params['current_time'] = current_time('H:i:s');
        $params['current_year'] = current_time('Y');

        return $params;
    }

    /**
     * Assemble the final output HTML
     *
     * @param array $rendered Rendered templates
     * @param string $widgetId Widget ID (unique instance ID)
     * @param string $widgetName Widget name
     * @param array $params Template parameters (for debug mode)
     * @param array $settings Widget settings (for visual editor overrides)
     * @param string $htmlTemplate Original HTML template (for visual editor mapping)
     * @param int|null $widgetDbId Widget database ID (for visual editor)
     * @param WidgetDefinition|null $definition Widget definition (for responsive CSS)
     * @return string
     */
    /**
     * Resolve theme_id to a normalized CSS-safe slug.
     * Cached per request to avoid repeated DB lookups.
     */
    private function resolveThemeSlug(int $themeId): string {
        if (isset(self::$themeSlugCache[$themeId])) {
            return self::$themeSlugCache[$themeId];
        }
        $repo = new \WPOS\Theme\ThemeRepository();
        $theme = $repo->getById($themeId);
        $name = $theme['name'] ?? '';
        $slug = preg_replace('/[^a-z0-9\-]/', '', str_replace('_', '-', strtolower($name)));
        // Return empty string for deleted/missing themes so the caller skips adding the class
        self::$themeSlugCache[$themeId] = $slug ?: '';
        return self::$themeSlugCache[$themeId];
    }

    private function assembleOutput(
        array $rendered,
        string $widgetId,
        string $widgetName,
        array $params = [],
        array $settings = [],
        string $htmlTemplate = '',
        ?int $widgetDbId = null,
        ?WidgetDefinition $definition = null
    ): string {
        $output = '';
        $htmlContent = $rendered['html'];

        // NOTE: Visual editor mapping injection is handled by the wpos/render/output filter
        // in VisualEditorController::injectVisualEditorData() to avoid duplicate injection

        // Apply instance overrides if present
        if ($this->overrideHandler !== null && !empty($settings['ewb_visual_overrides']) && is_array($settings['ewb_visual_overrides'])) {
            $htmlContent = $this->overrideHandler->applyOverrides(
                $htmlContent,
                $settings['ewb_visual_overrides']
            );
        }

        // On a buffered front-end page, CSS and JS that are the same for every instance print in a
        // shared form the page buffer prints once (PG-015, see WidgetAssetDedupe); otherwise per instance.
        $shareAssets = WidgetAssetDedupe::isActive()
            && !$this->isElementorEditor()
            && !WidgetAssetDedupe::htmlReusesId($htmlContent, $widgetId);
        $scopeClasses = [];

        // Add CSS (inline style tag)
        if (!empty($rendered['css'])) {
            $sharedCss = $shareAssets ? $this->sharedCssBlocks($rendered['css'], $widgetId, $widgetName, $settings, $definition) : null;
            if ($sharedCss !== null) {
                foreach ($sharedCss as $hash => $css) {
                    $scopeClasses[] = WidgetAssetDedupe::scopeClass($hash);
                    $output .= '<style type="text/css" data-ewb-widget="' . esc_attr($widgetName) . '" data-ewb-css="' . esc_attr($hash) . '">' . "\n";
                    $output .= $css;
                    $output .= "\n</style>\n";
                }
            } else {
                $css = $this->processCss($rendered['css'], $widgetId, $settings, $definition);
                $output .= '<style type="text/css" data-ewb-widget="' . esc_attr($widgetName) . '">' . "\n";
                $output .= $css;
                $output .= "\n</style>\n";
            }
        }

        // Add debug panel if debug mode is enabled
        $debugOutput = '';
        if ($this->isDebugMode()) {
            // Diagnostic aid only: whatever the panel trips over (odd item
            // shapes, unexpected values) must never take the widget down.
            try {
                $debugOutput = $this->renderDebugPanel($widgetName, $widgetId, $params, $definition);
            } catch (\Throwable $e) {
                $debugOutput = '';
            }
        }

        // Build wrapper classes: new wpc-widget + legacy ewb-widget (backward compat) + theme scope
        $wrapperClasses = 'wpc-widget wpc-widget-' . esc_attr($widgetName)
            . ' ewb-widget ewb-widget-' . esc_attr($widgetName);
        if ($definition && $definition->getThemeId()) {
            $themeSlug = $this->resolveThemeSlug($definition->getThemeId());
            if ($themeSlug) {
                $wrapperClasses .= ' wpc-theme-' . esc_attr($themeSlug);
            }
            // Enqueue this theme for footer output
            try {
                \WPOS\Core\Plugin::instance()
                    ->get(\WPOS\Theme\ThemeProvider::class)
                    ->enqueueThemeById($definition->getThemeId());
            } catch (\Throwable $e) {
                // Plugin not booted yet or container issue — skip silently
            }
        }
        foreach ($scopeClasses as $scopeClass) {
            $wrapperClasses .= ' ' . esc_attr($scopeClass);
        }
        $wrapperAttrs = 'id="' . esc_attr($widgetId) . '" class="' . $wrapperClasses . '"';

        // Add visual editor data attributes in editor mode
        if ($this->isElementorEditor()) {
            $wrapperAttrs .= ' data-ewb-widget-name="' . esc_attr($widgetName) . '"';
            $wrapperAttrs .= ' data-ewb-editable="true"';
        }

        $output .= '<div ' . $wrapperAttrs . '>';
        $output .= $debugOutput;
        $output .= $htmlContent;
        $output .= '</div>';

        // Add JS (inline script tag with strict mode and error handling)
        if (!empty($rendered['js'])) {
            $js = $this->processJs($rendered['js'], $widgetId);
            $jsHash = $shareAssets ? WidgetAssetDedupe::shareJs($js, $widgetId, $widgetName) : null;
            if ($jsHash !== null) {
                // The function once (deduped by the page buffer), then this instance's call, at the
                // same point in the page as the inline script it replaces.
                $output .= "\n<script type=\"text/javascript\" data-ewb-widget=\"" . esc_attr($widgetName) . "\" data-ewb-js=\"" . esc_attr($jsHash) . "\">\n";
                $output .= $this->sharedJavaScript($js, $jsHash);
                $output .= "\n</script>\n";
                // Guarded: if the kept definition never ran (first copy inside <template>/<noscript>,
                // or moved/dropped by a JS optimiser) this instance warns instead of throwing.
                $output .= "<script type=\"text/javascript\" data-ewb-widget=\"" . esc_attr($widgetName) . "\">"
                    . "(function(f){if(typeof f==='function'){f.call(void 0, '" . esc_js($widgetId) . "');}"
                    . "else if(window.console&&console.warn){console.warn('[EWB] shared script " . $jsHash . " for widget " . esc_js($widgetName) . " was not defined; " . esc_js($widgetId) . " not initialised');}})"
                    . '((window.' . WidgetAssetDedupe::JS_REGISTRY . " || {})['" . $jsHash . "']);"
                    . "</script>\n";
            } else {
                $js = $this->wrapJavaScript($js, $widgetId);
                $output .= "\n<script type=\"text/javascript\" data-ewb-widget=\"" . esc_attr($widgetName) . "\">\n";
                $output .= $js;
                $output .= "\n</script>\n";
            }
        }

        /**
         * Filter the final widget output
         * Allows visual editor to inject additional data or modify output
         *
         * @param string $output The assembled output
         * @param string $widgetName The widget name
         * @param array $settings Widget settings
         * @param array $params Template parameters
         */
        $output = apply_filters(
            'wpos/render/output',
            $output,
            $widgetName,
            $settings,
            $params
        );

        // Last, after every filter above had its say: WordPress's wptexturize() rewrites the `&`s
        // of any inline script or style that has a `<` before them (`i<n&&ok` becomes
        // `i<n&#038;&#038;ok`). See InlineCodeShield. Applies to the Elementor, Gutenberg, Divi and
        // WooCommerce placements alike, because they all print what this method returns.
        // The same wptexturize() curls the quotes and dashes of a code sample shown outside
        // <pre>/<code> (a <samp>, a syntax-highlighted <div class="language-jsx">). See CodeTextShield.
        return CodeTextShield::shieldMarkup(InlineCodeShield::shieldMarkup((string) $output));
    }

    /**
     * The items with every field their data source declares as HTML (a post's
     * rendered content, for one) turned into Twig Markup of its wp_kses_post()
     * sanitised form - the treatment rich-text settings get
     * (OutputEscaper::richTextSettings()). Output is escaped automatically
     * since #413, which printed such a field as visible tags. A repeater's
     * icon markup (`<name>_html`, which RepeaterSource builds from escaped
     * parts) counts too. Anything else stays a plain value.
     */
    private function markHtmlFields(WidgetDefinition $definition, array $settings, array $items): array {
        if ($items === []) {
            return $items;
        }

        try {
            $type = (string) ($settings['ds_type'] ?? '');
            if ($type === '') {
                $type = (string) (($definition->getDataSourceConfig() ?? [])['type'] ?? '');
            }
            $source = $type === '' ? null : $this->dataSourceRegistry->get($type);
            $fields = [];
            foreach (($source ? (array) $source->getAvailableFields() : []) as $field => $spec) {
                if (is_array($spec) && ($spec['type'] ?? '') === 'html') {
                    $fields[] = (string) $field;
                }
            }
        } catch (\Throwable $e) {
            return $items;
        }
        if ($fields === [] && $type !== 'repeater') {
            return $items;
        }

        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach ($item as $key => $value) {
                $html = in_array((string) $key, $fields, true)
                    || ($type === 'repeater' && is_string($key) && str_ends_with($key, '_html'));
                if ($html && is_string($value) && $value !== '') {
                    $item[$key] = new \Twig\Markup(wp_kses_post($value), 'UTF-8');
                }
            }
            $items[$i] = $item;
        }

        return $items;
    }

    /**
     * Process CSS template output
     *
     * @param string $css Raw CSS from template
     * @param string $widgetId Widget ID
     * @param array $settings Widget settings
     * @param WidgetDefinition|null $definition Widget definition
     * @return string Processed CSS with responsive media queries
     */
    private function processCss(string $css, string $widgetId, array $settings = [], ?WidgetDefinition $definition = null): string {
        // Strip CDATA tags if present
        $css = $this->stripCDATA($css);

        // Replace {{uc_id}} placeholder with actual widget ID
        $css = str_replace('{{uc_id}}', '#' . $widgetId, $css);
        $css = str_replace('{{ uc_id }}', '#' . $widgetId, $css);

        // Auto-scope CSS selectors if not already scoped
        // This is a simple approach - more sophisticated parsing could be added
        $lines = explode("\n", $css);
        $processed_lines = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            // Skip empty lines, comments, and @rules
            if (empty($trimmed) || strpos($trimmed, '/*') === 0 || strpos($trimmed, '@') === 0) {
                $processed_lines[] = $line;
                continue;
            }

            // Skip if already contains the widget ID
            if (strpos($line, '#' . $widgetId) !== false) {
                $processed_lines[] = $line;
                continue;
            }

            // Skip closing braces and property lines
            if (strpos($trimmed, '}') === 0 || strpos($trimmed, ':') !== false) {
                $processed_lines[] = $line;
                continue;
            }

            $processed_lines[] = $line;
        }

        $css = implode("\n", $processed_lines);

        return $css . $this->controlCss($widgetId, $settings, $definition);
    }

    /**
     * The CSS generated from the widget's control selectors for these settings
     * (regular, then responsive), as processCss() appends it.
     */
    private function controlCss(string $widgetId, array $settings, ?WidgetDefinition $definition): string {
        $css = '';

        // Generate CSS from regular (non-responsive) control selectors
        if ($definition !== null && !empty($settings)) {
            $regularCss = $this->generateRegularControlCss($definition, $settings, $widgetId);
            if (!empty($regularCss)) {
                $css .= "\n\n/* Control Styles */\n" . $regularCss;
            }
        }

        // Generate responsive CSS from control definitions
        if ($definition !== null && !empty($settings)) {
            $responsiveCss = $this->generateResponsiveCss($definition, $settings, $widgetId);
            if (!empty($responsiveCss)) {
                $css .= "\n\n/* Responsive Controls */\n" . $responsiveCss;
            }
        }

        return $css;
    }

    /**
     * Generate responsive CSS from control definitions with selectors
     *
     * Layer 3 Cache: Responsive CSS cached with hash-based keys
     *
     * @param WidgetDefinition $definition Widget definition
     * @param array $settings Widget settings
     * @param string $widgetId Widget ID
     * @return string Generated responsive CSS
     */
    private function generateResponsiveCss(WidgetDefinition $definition, array $settings, string $widgetId): string {
        // Generate cache key based on widget ID and settings hash
        $hash = md5(json_encode($settings) . $definition->getId() . '_responsive');
        // `_v2_`: the CSS is now escaped by context; a copy cached before that (an hour's TTL) must not be served.
        // Still matched by the `ewb_responsive_css_*` invalidation pattern; the generation retires it on every backend.
        $cacheKey = 'ewb_responsive_css_v2_' . CacheManager::cssGeneration() . '_' . $hash;

        // Check cache (Layer 3)
        $cached = $this->getCacheManager()->get($cacheKey);
        if ($cached !== null) {
            // Replace widget ID placeholders in cached CSS
            return str_replace('{{WIDGET_ID}}', $widgetId, $cached);
        }

        $css = '';
        $controls = $definition->getControls();

        if (empty($controls)) {
            return '';
        }

        // Import ResponsiveControlHandler
        require_once dirname(__DIR__) . '/Control/ResponsiveControlHandler.php';
        $handler = new \WPOS\Control\ResponsiveControlHandler();

        // Process all controls recursively
        // Use placeholder for widget ID to make cache reusable
        $css .= $this->processControlsForResponsiveCss($controls, $settings, '{{WIDGET_ID}}', $handler);

        // Cache the generated CSS (1 hour TTL)
        $this->getCacheManager()->set($cacheKey, $css, 3600);

        // Replace placeholder with actual widget ID
        return str_replace('{{WIDGET_ID}}', $widgetId, $css);
    }

    /**
     * Process controls recursively to generate responsive CSS
     *
     * @param array $controls Control definitions
     * @param array $settings Widget settings
     * @param string $widgetId Widget ID
     * @param \WPOS\Control\ResponsiveControlHandler $handler Responsive handler
     * @return string Generated CSS
     */
    private function processControlsForResponsiveCss(array $controls, array $settings, string $widgetId, $handler): string {
        $css = '';

        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            // Process sections recursively
            if ($type === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
                $css .= $this->processControlsForResponsiveCss($control['controls'], $settings, $widgetId, $handler);
                continue;
            }

            // Skip if not responsive
            if (empty($control['responsive']) || empty($control['selectors'])) {
                continue;
            }

            $controlName = $control['name'] ?? '';
            if (empty($controlName)) {
                continue;
            }

            // Check if control has responsive values
            if (!$handler::hasResponsiveValues($settings, $controlName)) {
                continue;
            }

            // Generate responsive CSS for each selector
            foreach ($control['selectors'] as $selector => $cssPattern) {
                // Replace {{WRAPPER}} with widget ID
                $selector = str_replace('{{WRAPPER}}', '#' . $widgetId, $selector);

                // Handle different control types
                if ($type === 'dimensions') {
                    // Dimensions control (top, right, bottom, left)
                    $property = $this->extractCssPropertyFromPattern($cssPattern);
                    if ($property) {
                        $css .= $handler::generateResponsiveDimensionsCSS(
                            $settings,
                            $controlName,
                            $selector,
                            $property
                        );
                    }
                } else {
                    // Regular control (single value)
                    $property = $this->extractCssPropertyFromPattern($cssPattern);
                    $unit = $this->extractUnitFromPattern($cssPattern);

                    if ($property) {
                        $css .= $handler::generateResponsiveCSS(
                            $settings,
                            $controlName,
                            $selector,
                            $property,
                            $unit
                        );
                    }
                }
            }
        }

        return $css;
    }

    /**
     * Generate CSS from regular (non-responsive) control selectors
     *
     * Layer 3 Cache: Control CSS cached with hash-based keys
     *
     * @param WidgetDefinition $definition Widget definition
     * @param array $settings Widget settings
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function generateRegularControlCss(WidgetDefinition $definition, array $settings, string $widgetId): string {
        // Generate cache key based on widget ID and settings hash
        $hash = md5(json_encode($settings) . $definition->getId());
        // `_v2_`: see generateResponsiveCss(); still matched by the `ewb_control_css_*` invalidation pattern.
        $cacheKey = 'ewb_control_css_v2_' . CacheManager::cssGeneration() . '_' . $hash;

        // Check cache (Layer 3)
        $cached = $this->getCacheManager()->get($cacheKey);
        if ($cached !== null) {
            // Replace widget ID placeholders in cached CSS
            return str_replace('{{WIDGET_ID}}', $widgetId, $cached);
        }

        $css = '';
        $controls = $definition->getControls();

        if (empty($controls)) {
            return '';
        }

        // Process all controls recursively
        // Use placeholder for widget ID to make cache reusable
        $css .= $this->processRegularControlSelectors($controls, $settings, '{{WIDGET_ID}}');

        // Cache the generated CSS (1 hour TTL)
        $this->getCacheManager()->set($cacheKey, $css, 3600);

        // Replace placeholder with actual widget ID
        return str_replace('{{WIDGET_ID}}', $widgetId, $css);
    }

    /**
     * Process controls recursively to generate CSS from regular control selectors
     *
     * @param array $controls Control definitions
     * @param array $settings Widget settings
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function processRegularControlSelectors(array $controls, array $settings, string $widgetId): string {
        $css = '';

        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            // Process sections recursively
            if ($type === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
                $css .= $this->processRegularControlSelectors($control['controls'], $settings, $widgetId);
                continue;
            }

            // Skip structure controls
            if (in_array($type, ['section', 'tab', 'divider', 'heading', 'raw_html'])) {
                continue;
            }

            // Skip responsive controls (they're handled separately)
            if (!empty($control['responsive'])) {
                continue;
            }

            // Skip if no selectors defined
            if (empty($control['selectors'])) {
                continue;
            }

            $controlName = $control['name'] ?? '';
            if (empty($controlName)) {
                continue;
            }

            // Get control value from settings
            $value = $settings[$controlName] ?? ($control['default'] ?? null);

            // Skip if no value
            if ($value === null || $value === '') {
                continue;
            }

            // Generate CSS for each selector
            foreach ($control['selectors'] as $selector => $cssPattern) {
                // Replace {{WRAPPER}} with widget ID
                $selector = str_replace('{{WRAPPER}}', '#' . $widgetId, $selector);

                // Generate CSS rule based on control type
                $cssRule = $this->generateCssRuleFromPattern($cssPattern, $value, $type);

                if (!empty($cssRule)) {
                    $css .= sprintf("%s { %s }\n", $selector, $cssRule);
                }
            }
        }

        return $css;
    }

    /**
     * Generate CSS rule from pattern and value
     *
     * The value is a setting anyone who can edit the page controls, and it lands in an inline <style>: every
     * substitution is escaped for the CSS context its control type declares (a colour, a URL, a number and unit,
     * anything else), so `red;}</style><script>` or `url(javascript:...)` cannot leave the declaration (C3).
     *
     * @param string $pattern CSS pattern (e.g., "color: {{VALUE}};")
     * @param mixed $value Control value
     * @param string $controlType Control type
     * @return string Generated CSS rule
     */
    private function generateCssRuleFromPattern(string $pattern, $value, string $controlType): string {
        // Handle different control types
        switch ($controlType) {
            case 'dimensions':
                // Dimensions: {top: 10, right: 10, bottom: 10, left: 10, unit: 'px'}
                if (is_array($value)) {
                    $pattern = str_replace('{{TOP}}', $this->cssLength($value['top'] ?? '0'), $pattern);
                    $pattern = str_replace('{{RIGHT}}', $this->cssLength($value['right'] ?? '0'), $pattern);
                    $pattern = str_replace('{{BOTTOM}}', $this->cssLength($value['bottom'] ?? '0'), $pattern);
                    $pattern = str_replace('{{LEFT}}', $this->cssLength($value['left'] ?? '0'), $pattern);
                    $pattern = str_replace('{{UNIT}}', OutputEscaper::cssUnit($value['unit'] ?? 'px'), $pattern);
                }
                break;

            case 'gaps':
                // Gaps: {row: 20, column: 20, unit: 'px'}
                if (is_array($value)) {
                    $row = $this->cssLength($value['row'] ?? '0');
                    $column = $this->cssLength($value['column'] ?? '0');
                    $unit = OutputEscaper::cssUnit($value['unit'] ?? 'px');
                    $pattern = str_replace('{{VALUE}}', "{$row}{$unit} {$column}{$unit}", $pattern);
                    $pattern = str_replace('{{ROW}}', $row, $pattern);
                    $pattern = str_replace('{{COLUMN}}', $column, $pattern);
                    $pattern = str_replace('{{UNIT}}', $unit, $pattern);
                }
                break;

            case 'url':
                // URL control: {url: 'http://...', is_external: false, nofollow: false}
                if (is_array($value)) {
                    $value = $value['url'] ?? '';
                }
                $pattern = str_replace('{{VALUE}}', OutputEscaper::cssUrl($value), $pattern);
                break;

            case 'slider':
                // Slider control: {size: 300, unit: 'px'}
                if (is_array($value)) {
                    $size = $this->cssLength($value['size'] ?? '0');
                    $unit = OutputEscaper::cssUnit($value['unit'] ?? 'px');
                    // Replace {{SIZE}} and {{UNIT}} first (preferred)
                    $pattern = str_replace('{{SIZE}}', $size, $pattern);
                    $pattern = str_replace('{{UNIT}}', $unit, $pattern);
                    // Also replace {{VALUE}} with combined value as fallback
                    $pattern = str_replace('{{VALUE}}', $size . $unit, $pattern);
                } else {
                    // Fallback if not an array (shouldn't happen)
                    $pattern = str_replace('{{VALUE}}', $this->cssLength($value), $pattern);
                }
                break;

            case 'color':
                // Color control: string value (hex, rgb, rgba)
                $pattern = str_replace('{{VALUE}}', OutputEscaper::cssColor($value), $pattern);
                break;

            case 'number':
                $pattern = str_replace('{{VALUE}}', $this->cssLength($value), $pattern);
                break;

            default:
                // Regular controls (text, number, etc.)
                // Ensure value is a string to prevent str_replace errors
                if (is_array($value)) {
                    // If it's an array, try to extract a sensible string value
                    if (isset($value['size']) && isset($value['unit'])) {
                        // Looks like a slider/dimension value
                        $value = $value['size'] . $value['unit'];
                    } elseif (isset($value['url'])) {
                        // Looks like a URL value
                        $value = $value['url'];
                    } else {
                        // Last resort: use empty string
                        $value = '';
                    }
                }
                $pattern = str_replace('{{VALUE}}', OutputEscaper::cssDeclarationValue($value), $pattern);
                break;
        }

        return $pattern;
    }

    /**
     * A control's number or length for a CSS declaration: unchanged when it is one, "0" when it is anything else,
     * and still empty when it is empty (an unset side of a dimensions control leaves the declaration invalid, as
     * it always did, instead of becoming a zero).
     *
     * @param mixed $value
     */
    private function cssLength($value): string {
        return trim((string) (is_scalar($value) ? $value : '')) === '' ? '' : OutputEscaper::cssNumber($value, '0');
    }

    /**
     * Extract CSS property name from pattern (e.g., "margin: {{VALUE}};" -> "margin")
     *
     * @param string $pattern CSS pattern
     * @return string|null Property name
     */
    private function extractCssPropertyFromPattern(string $pattern): ?string {
        if (preg_match('/^\s*([a-z-]+)\s*:/i', $pattern, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Extract unit placeholder from pattern (e.g., "{{UNIT}}" -> '')
     *
     * @param string $pattern CSS pattern
     * @return string Unit or empty string
     */
    private function extractUnitFromPattern(string $pattern): string {
        // If pattern contains {{UNIT}}, don't add unit (it's in the value)
        if (strpos($pattern, '{{UNIT}}') !== false) {
            return '';
        }
        // Otherwise, check for common units
        if (preg_match('/{{VALUE}}(px|em|%|rem|vh|vw)/', $pattern, $matches)) {
            return $matches[1];
        }
        return '';
    }

    /**
     * Process JavaScript template output
     *
     * @param string $js Raw JavaScript
     * @param string $widgetId Widget ID
     * @return string Processed JavaScript
     */
    private function processJs(string $js, string $widgetId): string {
        // Replace placeholders
        $js = str_replace('{{uc_id}}', $widgetId, $js);
        $js = str_replace('{{ uc_id }}', $widgetId, $js);

        return $js;
    }

    /**
     * The widget's JS as a function registered under its hash, taking the
     * instance id: the same bytes for every instance, so the page buffer keeps
     * one (WidgetAssetDedupe). Runs the user code exactly as wrapJavaScript()
     * does, with `widgetId` and `widget` bound to the calling instance.
     */
    private function sharedJavaScript(string $js, string $hash): string {
        $js = $this->stripCDATA($js);
        $function = "(window." . WidgetAssetDedupe::JS_REGISTRY . " = window." . WidgetAssetDedupe::JS_REGISTRY . " || {})['__EWB_HASH__'] = function(widgetId) {\n  'use strict';\n  \n"
            . self::JS_WRAPPER_BODY . "};";

        // Hash first, so a token in the user's code is never replaced.
        $function = str_replace("'__EWB_HASH__'", "'" . $hash . "'", $function);
        return str_replace('__EWB_USER_JS__', $js, $function);
    }

    /**
     * The widget's CSS as shared blocks (hash => CSS): the template's CSS and,
     * separately, the CSS of its control settings, each scoped to a class every
     * instance with the same CSS carries. Null when any part uses the instance
     * id in a way a shared scope cannot express; the caller then prints the
     * per-instance CSS as before.
     *
     * @return array<string, string>|null
     */
    private function sharedCssBlocks(string $rawCss, string $widgetId, string $widgetName, array $settings, ?WidgetDefinition $definition): ?array {
        $blocks = [];
        foreach ([$this->processCss($rawCss, $widgetId), ltrim($this->controlCss($widgetId, $settings, $definition), "\n")] as $part) {
            if (trim($part) === '') {
                continue;
            }
            $shared = WidgetAssetDedupe::shareCss($part, $widgetId, $widgetName);
            if ($shared === null) {
                return null;
            }
            $blocks[$shared['hash']] = $shared['css'];
        }

        return $blocks === [] ? null : $blocks;
    }

    /**
     * Wrap JavaScript in strict mode IIFE with error handling
     *
     * Prevents global scope pollution and provides comprehensive error handling.
     * The IIFE creates an isolated scope, and strict mode prevents common
     * JavaScript pitfalls.
     *
     * @param string $js Raw JavaScript code
     * @param string $widgetId Widget ID
     * @return string Wrapped JavaScript
     */
    private function wrapJavaScript(string $js, string $widgetId): string {
        // Strip CDATA tags if present
        $js = $this->stripCDATA($js);

        // NB: must use str_replace, not sprintf — user JS commonly contains literal '%' chars
        // (CSS percentages like '50%', math like 'x % 2', regex, etc.) which sprintf would
        // interpret as format specifiers and silently mangle the output, producing unparseable
        // JavaScript. Tokens are double-underscore sentinels unlikely to collide with real JS.
        $template = "(function() {\n  'use strict';\n  \n  const widgetId = '__EWB_WIDGET_ID__';\n" . self::JS_WRAPPER_BODY . "})();";

        // Replace user JS first so the widget-id replacement can't accidentally land inside it.
        $withJs = str_replace('__EWB_USER_JS__', $js, $template);
        return str_replace('__EWB_WIDGET_ID__', esc_js($widgetId), $withJs);
    }

    /**
     * Check if in Elementor editor or preview mode
     * Returns true in BOTH the editor frame AND the preview iframe
     *
     * @return bool
     */
    private function isElementorEditor(): bool {
        if (!class_exists('\Elementor\Plugin') || !\Elementor\Plugin::$instance) {
            return false;
        }

        $plugin = \Elementor\Plugin::$instance;

        // Check if we're in the editor frame (edit mode)
        if ($plugin->editor && $plugin->editor->is_edit_mode()) {
            return true;
        }

        // Check if we're in the preview iframe (preview mode)
        // This is critical - the preview iframe is NOT in edit mode but IS in preview mode
        if ($plugin->preview && $plugin->preview->is_preview_mode()) {
            return true;
        }

        // Fallback: check for elementor-preview query parameter
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['elementor-preview']) || isset($_GET['elementor_preview'])) {
            return true;
        }

        return false;
    }

    /**
     * Check if in preview mode
     *
     * @return bool
     */
    private function isPreview(): bool {
        if (!class_exists('\Elementor\Plugin') || !\Elementor\Plugin::$instance) {
            return false;
        }
        return \Elementor\Plugin::$instance->preview && \Elementor\Plugin::$instance->preview->is_preview_mode();
    }

    /**
     * Preview a template without a full widget definition
     *
     * @param string $html HTML template
     * @param string $css CSS template
     * @param string $js JS template
     * @param array $params Parameters
     * @return string
     */
    public function preview(string $html, string $css = '', string $js = '', array $params = []): string {
        $widgetId = 'ewb_preview_' . uniqid();

        $params = array_merge($this->buildParams($params, [], $widgetId), $params);

        $rendered = $this->twig->renderMultiple([
            'html' => $html,
            'css' => $css,
            'js' => $js,
        ], $params);

        return $this->assembleOutput($rendered, $widgetId, 'preview', $params, [], $html, null, null);
    }

    /**
     * Check if debug mode is enabled
     * Debug mode is enabled via URL parameter: ?ewb_debug=1, for users who
     * can manage options only. The panel prints the widget's settings, data
     * source items and the current user and post, so it is never shown to
     * visitors (a bare `?ewb_debug=1` from an anonymous request is ignored).
     *
     * @return bool
     */
    private function isDebugMode(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['ewb_debug']) || $_GET['ewb_debug'] !== '1') {
            return false;
        }

        return function_exists('current_user_can') && current_user_can('manage_options');
    }

    /**
     * Render the debug panel showing all available template variables
     *
     * @param string $widgetName Widget name
     * @param string $widgetId Widget ID
     * @param array $params All template parameters
     * @param WidgetDefinition|null $definition Widget definition for control info
     * @return string Debug panel HTML
     */
    private function renderDebugPanel(string $widgetName, string $widgetId, array $params, ?WidgetDefinition $definition = null): string {
        $html = '<div class="ewb-debug-panel" style="
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            color: #e2e8f0;
            padding: 20px;
            margin-bottom: 20px;
            border-radius: 8px;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 13px;
            line-height: 1.6;
            border: 1px solid #334155;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.3);
        ">';

        // Header
        $html .= '<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; padding-bottom: 10px; border-bottom: 1px solid #334155;">';
        $html .= '<h4 style="margin: 0; color: #22d3ee; font-size: 14px; font-weight: 600;">🔍 EWB Debug: ' . esc_html($widgetName) . '</h4>';
        $html .= '<span style="color: #94a3b8; font-size: 11px;">Widget ID: ' . esc_html($widgetId) . '</span>';
        $html .= '</div>';

        // Usage hint
        $html .= '<div style="background: #0f172a; padding: 10px 12px; border-radius: 4px; margin-bottom: 15px; color: #94a3b8; font-size: 11px;">';
        $html .= '💡 <strong>Usage:</strong> Copy variable syntax (e.g., <code style="background:#1e293b;padding:2px 6px;border-radius:3px;color:#fbbf24;">{{ variable_name }}</code>) into your Twig template. Remove <code style="background:#1e293b;padding:2px 6px;border-radius:3px;color:#fbbf24;">?ewb_debug=1</code> from URL to hide this panel.';
        $html .= '</div>';

        // Control definitions (show available controls with types)
        if ($definition !== null && !empty($definition->getControls())) {
            $html .= $this->renderControlDefinitions($definition->getControls());
        }

        // Items section (most important for data-driven widgets)
        if (!empty($params['items'])) {
            $html .= $this->renderDebugSection('📦 Items (Data Source)', $params['items'], 'items');
        }

        // Widget settings (controls)
        $settings = array_filter($params, function($key) {
            return !in_array($key, ['items', 'first_item', 'last_item', 'current_user', 'current_post', 'site_url', 'home_url', 'theme_url', 'plugin_url', 'is_logged_in', 'is_editor', 'is_preview', 'is_admin', 'current_date', 'current_time', 'current_year', 'uc_id', 'uc_num_items']);
        }, ARRAY_FILTER_USE_KEY);

        if (!empty($settings)) {
            $html .= $this->renderDebugSection('⚙️ Widget Settings (Controls)', $settings, '');
        }

        // System variables
        $systemVars = [
            'uc_id' => $params['uc_id'] ?? '',
            'uc_num_items' => $params['uc_num_items'] ?? 0,
            'site_url' => $params['site_url'] ?? '',
            'home_url' => $params['home_url'] ?? '',
            'theme_url' => $params['theme_url'] ?? '',
            'plugin_url' => $params['plugin_url'] ?? '',
            'is_logged_in' => $params['is_logged_in'] ?? false,
            'is_editor' => $params['is_editor'] ?? false,
            'is_preview' => $params['is_preview'] ?? false,
            'is_admin' => $params['is_admin'] ?? false,
            'current_date' => $params['current_date'] ?? '',
            'current_time' => $params['current_time'] ?? '',
            'current_year' => $params['current_year'] ?? '',
        ];
        $html .= $this->renderDebugSection('🌐 System Variables', $systemVars, '');

        // Current user
        if (!empty($params['current_user'])) {
            $html .= $this->renderDebugSection('👤 Current User', $params['current_user'], 'current_user');
        }

        // Current post
        if (!empty($params['current_post'])) {
            $html .= $this->renderDebugSection('📄 Current Post', $params['current_post'], 'current_post');
        }

        $html .= '</div>';

        return $html;
    }

    /**
     * Render a debug section
     *
     * @param string $title Section title
     * @param mixed $data Data to display
     * @param string $prefix Variable prefix for Twig syntax
     * @return string
     */
    private function renderDebugSection(string $title, $data, string $prefix): string {
        $html = '<details style="margin-bottom: 10px;" open>';
        $html .= '<summary style="cursor: pointer; padding: 8px 12px; background: #1e293b; border-radius: 4px; font-weight: 500; color: #f1f5f9;">' . esc_html($title) . '</summary>';
        $html .= '<div style="padding: 12px; background: #0f172a; border-radius: 0 0 4px 4px; margin-top: 2px;">';

        if ($prefix === 'items' && is_array($data) && !empty($data)) {
            // Special handling for items array
            $html .= '<p style="color: #94a3b8; margin: 0 0 10px 0;">Total items: <strong style="color: #22d3ee;">' . count($data) . '</strong></p>';
            $html .= '<p style="color: #94a3b8; margin: 0 0 10px 0;">Loop syntax: <code style="background:#1e293b;padding:2px 6px;border-radius:3px;color:#a78bfa;">{% for item in items %}...{% endfor %}</code></p>';

            // Show first item structure
            $firstItem = $data[0];
            $html .= '<div style="margin-top: 10px; padding-top: 10px; border-top: 1px solid #334155;">';
            $html .= '<p style="color: #fbbf24; margin: 0 0 8px 0; font-weight: 500;">Sample item structure (first item):</p>';
            $html .= $this->renderVariableList($firstItem, 'item');
            $html .= '</div>';
        } else {
            $html .= $this->renderVariableList($data, $prefix);
        }

        $html .= '</div></details>';
        return $html;
    }

    /**
     * Render a list of variables with their values
     *
     * @param mixed $data Data to display
     * @param string $prefix Variable prefix
     * @param int $depth Current nesting depth
     * @return string
     */
    private function renderVariableList($data, string $prefix, int $depth = 0): string {
        if ($depth > 3) {
            return '<span style="color: #94a3b8;">(nested data...)</span>';
        }

        $html = '';

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $varName = $prefix ? $prefix . '.' . $key : $key;
                $twigSyntax = '{{ ' . $varName . ' }}';

                $html .= '<div style="display: flex; gap: 10px; padding: 4px 0; border-bottom: 1px solid #1e293b; align-items: flex-start;">';

                // Variable name and syntax
                $html .= '<div style="min-width: 200px; flex-shrink: 0;">';
                $html .= '<code style="background:#1e293b;padding:2px 6px;border-radius:3px;color:#fbbf24;font-size:12px;">' . esc_html($twigSyntax) . '</code>';
                $html .= '</div>';

                // Value
                $html .= '<div style="flex: 1; overflow: hidden;">';
                if (is_array($value)) {
                    if ($this->isAssociativeArray($value)) {
                        // Nested object
                        $html .= '<details style="margin: 0;"><summary style="cursor:pointer;color:#a78bfa;font-size:12px;">Object (' . count($value) . ' properties)</summary>';
                        $html .= '<div style="padding-left: 15px; margin-top: 5px;">';
                        $html .= $this->renderVariableList($value, $varName, $depth + 1);
                        $html .= '</div></details>';
                    } elseif (!empty($value) && is_array($value[0] ?? null)) {
                        // Array of objects
                        $html .= '<details style="margin: 0;"><summary style="cursor:pointer;color:#a78bfa;font-size:12px;">Array (' . count($value) . ' items)</summary>';
                        $html .= '<div style="padding-left: 15px; margin-top: 5px;">';
                        $html .= '<p style="color:#94a3b8;margin:0 0 5px 0;font-size:11px;">Loop: <code style="background:#1e293b;padding:2px 4px;border-radius:2px;">{% for ' . esc_html($key) . ' in ' . esc_html($varName) . ' %}</code></p>';
                        $html .= $this->renderVariableList($value[0], $key, $depth + 1);
                        $html .= '</div></details>';
                    } else {
                        // Simple array
                        $displayValue = implode(', ', array_map(function($v) {
                            return is_scalar($v) ? (string)$v : gettype($v);
                        }, array_slice($value, 0, 5)));
                        if (count($value) > 5) $displayValue .= '...';
                        $html .= '<span style="color: #94a3b8; font-size: 12px;">[' . esc_html($displayValue) . ']</span>';
                    }
                } elseif (is_bool($value)) {
                    $html .= '<span style="color: ' . ($value ? '#22c55e' : '#ef4444') . '; font-size: 12px;">' . ($value ? 'true' : 'false') . '</span>';
                } elseif (is_null($value)) {
                    $html .= '<span style="color: #94a3b8; font-style: italic; font-size: 12px;">null</span>';
                } elseif (is_string($value) && strlen($value) > 100) {
                    $html .= '<span style="color: #e2e8f0; font-size: 12px;" title="' . esc_attr($value) . '">' . esc_html(substr($value, 0, 100)) . '...</span>';
                } else {
                    $html .= '<span style="color: #e2e8f0; font-size: 12px;">' . esc_html((string)$value) . '</span>';
                }
                $html .= '</div>';

                $html .= '</div>';
            }
        }

        return $html;
    }

    /**
     * Check if array is associative
     *
     * @param array $arr Array to check
     * @return bool
     */
    private function isAssociativeArray(array $arr): bool {
        if (empty($arr)) return false;
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    /**
     * Render control definitions panel
     *
     * @param array $controls Control definitions
     * @return string HTML output
     */
    private function renderControlDefinitions(array $controls): string {
        $html = '<details style="margin-bottom: 10px;" open>';
        $html .= '<summary style="cursor: pointer; padding: 8px 12px; background: #1e293b; border-radius: 4px; font-weight: 500; color: #f1f5f9;">📝 Available Controls</summary>';
        $html .= '<div style="padding: 12px; background: #0f172a; border-radius: 0 0 4px 4px; margin-top: 2px;">';

        $html .= '<p style="color: #94a3b8; margin: 0 0 10px 0; font-size: 11px;">These controls can be used in your templates. Click on a control name to copy its syntax.</p>';

        // Flatten nested controls (sections)
        $flatControls = $this->flattenControls($controls);

        if (empty($flatControls)) {
            $html .= '<p style="color: #94a3b8;">No controls defined.</p>';
        } else {
            $html .= '<table style="width: 100%; border-collapse: collapse; font-size: 12px;">';
            $html .= '<thead><tr style="border-bottom: 1px solid #334155;">';
            $html .= '<th style="text-align: left; padding: 8px; color: #22d3ee;">Control Name</th>';
            $html .= '<th style="text-align: left; padding: 8px; color: #22d3ee;">Type</th>';
            $html .= '<th style="text-align: left; padding: 8px; color: #22d3ee;">Twig Syntax</th>';
            $html .= '<th style="text-align: left; padding: 8px; color: #22d3ee;">Responsive</th>';
            $html .= '</tr></thead>';
            $html .= '<tbody>';

            foreach ($flatControls as $control) {
                $name = $control['name'] ?? '';
                $type = $control['type'] ?? 'text';
                $responsive = !empty($control['responsive']) ? 'Yes' : 'No';

                if (empty($name) || in_array($type, ['section', 'tab', 'divider', 'heading'])) {
                    continue;
                }

                $twigSyntax = '{{ settings.' . $name . ' }}';
                $responsiveSyntax = $responsive === 'Yes' ? '{{ settings.' . $name . '|responsive(\'tablet\') }}' : '';

                $html .= '<tr style="border-bottom: 1px solid #1e293b;">';
                $html .= '<td style="padding: 8px; color: #fbbf24; font-family: monospace;">' . esc_html($name) . '</td>';
                $html .= '<td style="padding: 8px; color: #a78bfa;">' . esc_html($type) . '</td>';
                $html .= '<td style="padding: 8px;"><code style="background:#1e293b;padding:2px 6px;border-radius:3px;color:#fbbf24;font-size:11px;">' . esc_html($twigSyntax) . '</code></td>';
                $html .= '<td style="padding: 8px; color: ' . ($responsive === 'Yes' ? '#10b981' : '#6b7280') . ';">' . $responsive;

                if ($responsiveSyntax) {
                    $html .= '<br><code style="background:#1e293b;padding:2px 6px;border-radius:3px;color:#a78bfa;font-size:10px;margin-top:4px;display:inline-block;">' . esc_html($responsiveSyntax) . '</code>';
                }

                $html .= '</td>';
                $html .= '</tr>';
            }

            $html .= '</tbody></table>';
        }

        $html .= '</div></details>';
        return $html;
    }

    /**
     * Flatten nested control definitions (extract from sections)
     *
     * @param array $controls Control array
     * @return array Flattened controls
     */
    private function flattenControls(array $controls): array {
        $flat = [];

        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            // If it's a section, extract its controls
            if ($type === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
                $flat = array_merge($flat, $this->flattenControls($control['controls']));
            } else {
                $flat[] = $control;
            }
        }

        return $flat;
    }

    /**
     * Get or initialize cache manager
     *
     * @return CacheManager
     */
    private function getCacheManager(): CacheManager {
        if ($this->cacheManager === null) {
            $this->cacheManager = new CacheManager();
        }
        return $this->cacheManager;
    }

    /**
     * Strip CDATA tags from template content
     *
     * Handles CDATA tags that might be present in templates,
     * including nested and malformed variants.
     *
     * This runs on RENDERED output, so it must not decode HTML entities: the
     * rendered text contains setting values, and decoding turned an
     * entity-encoded `&lt;/style&gt;&lt;script&gt;` in a value back into live
     * markup inside the <style>/<script> tag it is printed into (X2).
     *
     * @param string $content Template content
     * @return string Content without CDATA tags
     */
    private function stripCDATA(string $content): string {
        // Remove CDATA tags
        $content = preg_replace('/<!\[CDATA\[/', '', $content);
        $content = preg_replace('/\]\]>/', '', $content);

        // Handle nested CDATA (in case of multiple levels)
        $maxIterations = 5; // Prevent infinite loops
        $iteration = 0;
        while (strpos($content, '<![CDATA[') !== false && $iteration < $maxIterations) {
            $content = preg_replace('/<!\[CDATA\[/', '', $content);
            $content = preg_replace('/\]\]>/', '', $content);
            $iteration++;
        }

        return trim($content);
    }
}
