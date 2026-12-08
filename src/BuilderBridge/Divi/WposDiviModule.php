<?php
namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

use WPOS\Widget\WidgetDefinition;

/**
 * Base class for WPOS widgets registered as Divi modules.
 *
 * Each active EWB widget is registered as a SUBCLASS of this base class
 * (one PHP class per widget, generated dynamically) so Divi's per-class
 * `$_fields_unprocessed` cache stays per-widget. If we used one shared
 * class for N widgets, every widget in the Visual Builder would render
 * widget #1's fields — see DiviModuleRegistry::register() for how the
 * subclasses are minted.
 *
 * The configMap is populated:
 *   1. eagerly by DiviModuleRegistry::register() on init/et_builder_ready, AND
 *   2. lazily by getWidgetConfig() on first access for any slug not yet
 *      resolved — so a public front-end shortcode render that doesn't
 *      go through the registry path still finds its definition.
 */
class WposDiviModule extends \ET_Builder_Module {

    /**
     * Static config map: slug → WidgetDefinition.
     */
    private static array $configMap = [];

    /**
     * Slugs we've already attempted lazy resolution for (to avoid
     * repeated repository lookups for missing widgets).
     */
    private static array $resolvedSlugs = [];

    /**
     * Visual Builder support mode.
     *
     * v2.1.245+ ships `assets/builder-bridge/divi4-vb-modules.js` which
     * registers a React.Component subclass against every active wpc_*
     * shortcode slug via Divi's `et_builder_api_ready` event +
     * `ET_Builder.API.registerModules` API. The component AJAX-fetches
     * the server-rendered HTML from /wpcursor-bridge/v1/divi-render-module
     * and dangerouslySetInnerHTML's it — output is byte-identical to the
     * public render path because both go through DiviModuleRenderer.
     *
     * With that JS registered, declaring `vb_support = 'on'` is now safe
     * AND silences the "this third party module is not fully compatible"
     * warning that Divi shows for any module declaring 'partial'.
     *
     * History (for archaeology):
     *   - v2.1.242: 'partial' (warning shown, server-rendered preview).
     *   - v2.1.243: tried 'on' without the JS — Divi dumped raw React
     *               source into the canvas. Rolled back.
     *   - v2.1.244: rollback to 'partial'.
     *   - v2.1.245: 'on' + JS bundle (this version).
     */
    public $vb_support = 'on';

    /**
     * Register a widget config for a given slug.
     *
     * Called eagerly by DiviModuleRegistry on init/et_builder_ready.
     */
    public static function registerWidgetConfig(string $slug, WidgetDefinition $definition): void {
        self::$configMap[$slug] = $definition;
        self::$resolvedSlugs[$slug] = true;
    }

    /**
     * Compute the canonical safe-name used to mint a widget's Divi shortcode
     * slug (`et_pb_wpc_<safeName>`) and Divi 5 block slug (`divi/wpc-<safeName>`).
     *
     * The leading `wpc_` strip below is what makes a widget literally named
     * `wpc_navbar` mint a single-prefix slug (`et_pb_wpc_navbar`) rather than
     * a double-prefix one (`et_pb_wpc_wpc_navbar`). Pre-v2.1.242 the registry
     * blindly prepended `wpc_` to every widget name, so widgets whose own
     * names already started with `wpc_` shipped with awkward double-prefix
     * shortcodes that the BB MCP element-tree convention couldn't address
     * naturally — agent had to write `type:"wpc_wpc_navbar"` to target
     * `et_pb_wpc_wpc_navbar`. After the strip, `type:"wpc_navbar"` matches
     * `et_pb_wpc_navbar` for either widget naming style.
     *
     * Both DiviModuleRegistry::register() and getWidgetConfig() must call
     * this helper so eager population and lazy slug-lookup agree.
     */
    public static function widgetNameToSafeName(string $name): string {
        // One spelling, shared with code that runs without Divi (WidgetUsage).
        return DiviNames::safeName($name);
    }

    /**
     * Thin shortcode render handler — used as the `add_shortcode` callback
     * registered on `init` priority 11 BEFORE Divi's full ET_Builder_Module
     * subclass instantiation (which happens later on `et_builder_ready`).
     *
     * Why this exists: `parent::__construct()` of ET_Builder_Module is the
     * thing that calls `add_shortcode($slug, [$this, 'render'])` internally,
     * so historically we had to instantiate the subclasses early to make
     * shortcodes resolve on public renders. But early instantiation breaks
     * Divi's Visual Builder bootstrap (its React init races against our
     * 9-modules-worth of constructor side effects). Splitting the work:
     *   - init pri 11:        thin add_shortcode($slug, shortcodeRender) per slug
     *   - et_builder_ready:   full subclass instantiation; ET_Builder_Module's
     *                         add_shortcode call overwrites the thin handler
     *                         with the full ET_Builder_Module-bound one. Output
     *                         is byte-identical because both delegate to
     *                         DiviModuleRenderer::render().
     *
     * Signature matches WP shortcode callback: ($atts, $content, $tag).
     */
    public static function shortcodeRender($atts, $content = '', $tag = ''): string {
        $slug = is_string($tag) && $tag !== '' ? $tag : '';
        if ($slug === '') {
            return '';
        }

        $definition = self::getWidgetConfig($slug);
        if (!$definition) {
            return '<!-- WPOS widget definition not found for: ' . \esc_html($slug) . ' -->';
        }

        $props = is_array($atts) ? $atts : [];
        return DiviModuleRenderer::render($slug, $props, $definition, $content);
    }

    /**
     * Get the widget definition for a slug.
     *
     * If not in the eager configMap, attempts a lazy lookup against the
     * EWB repository (slug → safeName → WidgetDefinition by name). This
     * is what saves the public front-end render path: shortcodes can
     * resolve their definition even if et_builder_ready never fired
     * during this request.
     */
    public static function getWidgetConfig(string $slug): ?WidgetDefinition {
        if (isset(self::$configMap[$slug])) {
            return self::$configMap[$slug];
        }

        // Avoid hammering the repository for a slug we've already missed.
        if (isset(self::$resolvedSlugs[$slug])) {
            return null;
        }
        self::$resolvedSlugs[$slug] = true;

        if (!\class_exists('\\WPOS\\Core\\Plugin')) {
            return null;
        }

        // Strip et_pb_wpc_ prefix to recover the safeName the registry used.
        $prefix = 'et_pb_wpc_';
        if (\strncmp($slug, $prefix, \strlen($prefix)) !== 0) {
            return null;
        }
        $safeName = \substr($slug, \strlen($prefix));
        if ($safeName === '' || $safeName === false) {
            return null;
        }

        try {
            $ewb = \WPOS\Core\Plugin::instance();
            $repo = $ewb->get(\WPOS\Database\WidgetRepository::class);
            $widgets = $repo->getAll();
        } catch (\Throwable $e) {
            return null;
        }

        foreach ($widgets as $definition) {
            if (!$definition->isActive()) {
                continue;
            }
            $name = $definition->getName();
            if (empty($name)) {
                continue;
            }
            // Use the canonical helper — same logic the registry applies when
            // minting slugs, so eager + lazy lookup stay in sync.
            $candidate = self::widgetNameToSafeName($name);
            if ($candidate === $safeName) {
                self::$configMap[$slug] = $definition;
                return $definition;
            }
        }

        return null;
    }

    /**
     * Constructor.
     *
     * In the registration path, called as `new SubClass(['slug' => 'et_pb_wpc_*'])`.
     * In Divi's partial-mode AJAX path, called as `new SubClass()` with no args
     * — in that case the subclass exposes its own slug as a class constant
     * (set when DiviModuleRegistry mints the subclass). $this->slug is read
     * from there if not provided in $args.
     */
    public function __construct(array $args = []) {
        if (!empty($args['slug'])) {
            $this->slug = $args['slug'];
        } elseif (\defined(static::class . '::WPC_SLUG')) {
            $this->slug = constant(static::class . '::WPC_SLUG');
        }
        parent::__construct();
    }

    /**
     * Initialize module properties from the widget definition.
     *
     * Called by ET_Builder_Module::__construct(). At this point $this->slug
     * is set (either from $args or from the subclass's WPC_SLUG constant).
     */
    public function init(): void {
        $definition = self::getWidgetConfig($this->slug ?? '');

        if (!$definition) {
            $this->name = 'WPOS Widget';
            return;
        }

        $this->name             = $definition->getTitle() ?: $definition->getName();
        $this->main_css_element = '%%order_class%%';
        $this->settings_modal_toggles = DiviControlMapper::buildToggleSlugs($definition);
    }

    /**
     * Define module fields from widget controls.
     */
    public function get_fields(): array {
        $definition = self::getWidgetConfig($this->slug ?? '');
        if (!$definition) {
            return [];
        }
        return DiviControlMapper::mapControlsToFields($definition->getControls());
    }

    /**
     * Define advanced fields (typography, border, shadow) from group controls.
     */
    public function get_advanced_fields_config(): array {
        $definition = self::getWidgetConfig($this->slug ?? '');
        if (!$definition) {
            return [];
        }
        return DiviAdvancedFieldMapper::mapControls($definition->getControls());
    }

    /**
     * Render the module output.
     *
     * Slug resolution priority: $render_slug (passed by Divi) > $this->slug
     * (set by constructor or subclass constant). Either should be present;
     * if both somehow miss, we return a comment rather than fataling.
     */
    public function render($attrs, $content = null, $render_slug = null) {
        $slug = $render_slug ?: ($this->slug ?? '');
        if ($slug === '') {
            return '<!-- WPOS widget render: missing slug -->';
        }

        $definition = self::getWidgetConfig($slug);
        if (!$definition) {
            return '<!-- WPOS widget definition not found for: ' . \esc_html($slug) . ' -->';
        }

        // Front-end render uses $attrs (already shortcode-decoded) as the
        // source of truth. $this->props can be stale from a sibling instance
        // when many widgets are on the same page. Fall back to props only
        // if attrs is empty (shouldn't happen in practice).
        $props = \is_array($attrs) && !empty($attrs) ? $attrs : (\is_array($this->props ?? null) ? $this->props : []);

        return DiviModuleRenderer::render($slug, $props, $definition, $content);
    }
}
