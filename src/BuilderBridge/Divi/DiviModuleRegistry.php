<?php
namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

/**
 * Scans active EWB widgets and registers each as a native Divi module —
 * for BOTH the Divi 4 shortcode model AND the Divi 5 block model.
 *
 * Divi 4 path: each widget is bound to one of a fixed pool of pre-declared
 * subclasses of WposDiviModule (Stubs/DiviModuleSlotNNN, see
 * DiviModuleSlots). ET_Builder_Module's constructor side-effect is
 * `add_shortcode('et_pb_wpc_<name>', …)`, so on a Divi 4 page render WP
 * resolves saved [et_pb_wpc_*] shortcodes through the subclass's render().
 *
 * Divi 5 path: each widget is registered via `register_block_type` with a
 * render_callback that delegates to DiviModuleRenderer (same renderer the
 * Divi 4 subclass uses, so widget HTML is identical across page models).
 * Block name is `divi/wpc-<safeName>` with hyphens replacing underscores
 * to match WordPress's kebab-case block-slug convention.
 *
 * Hooked to BOTH (see Plugin.php for the wiring):
 *  - `init` priority 11 — fires on every request, after Divi's core init
 *    at priority 9 (so ET_Builder_Module + Divi 5's block API both exist).
 *    Runs full registration: configMap populated, per-widget Divi 4
 *    slot classes bound + instantiated, AND Divi 5 block_types registered.
 *    The Divi 4 instantiation is what triggers add_shortcode; the Divi 5
 *    register_block_type is what triggers add_filter on render_block — both
 *    are required for public page renders to work without a builder pass.
 *  - `et_builder_ready` — belt-and-suspenders for Divi flows that load
 *    the Visual Builder without first hitting `init` priority 11 (e.g.
 *    partial-mode VB preview AJAX). Idempotent via static guards.
 *
 * The $forBuilder parameter is preserved for API stability but both
 * call sites now pass `true`. Public renders need both shortcode and
 * block paths registered, regardless of whether the VB is loading.
 *
 * Soft dependency on the WPOS plugin: if it is not active, silently skips.
 */
class DiviModuleRegistry {

    /**
     * Slot classes already instantiated this request (process-wide), keyed
     * by class name, so a repeat et_builder_ready does not re-register them.
     */
    private static array $instantiated = [];

    /**
     * Track which Divi 5 block types we've already registered (process-wide).
     * Keyed by safeName. Prevents WP_Block_Type_Registry "duplicate type"
     * notices when register() fires repeatedly via the dual-hook setup.
     */
    private static array $registeredBlocks = [];

    /**
     * Register all active EWB widgets as Divi modules.
     *
     * Idempotent across repeat fires of any single hook (et_builder_ready
     * and init both fire once per request, but in some Divi flows
     * et_builder_ready fires more than once).
     *
     * @param bool $forBuilder true when called from et_builder_ready
     *                          (instantiates modules so Divi registers them);
     *                          false when called from `init` (only mints
     *                          subclasses + populates configMap so render
     *                          path resolves cleanly).
     */
    public static function register(bool $forBuilder = false): void {
        // Per-mode idempotency.
        static $configDone = false;
        static $builderDone = false;

        if ($configDone && (!$forBuilder || $builderDone)) {
            return;
        }

        // Guard: WPOS must be active.
        if (!class_exists('\\WPOS\\Core\\Plugin')) {
            return;
        }

        // Guard: Divi must be loaded.
        //
        // Why this lives BEFORE Phase 1: Phase 1 calls
        // `WposDiviModule::registerWidgetConfig(...)`, which forces PHP to
        // autoload WposDiviModule. That class is declared as
        // `extends \ET_Builder_Module`, and PHP resolves the parent class at
        // class-declaration time — so just opening the file fatals on
        // non-Divi sites. The `class_exists` check that used to live below
        // Phase 1/2A was unreachable: autoload had already crashed.
        //
        // Both registration paths (Divi 4 [et_pb_wpc_*] shortcodes and Divi 5
        // divi/wpc-* blocks) are no-ops on non-Divi sites — nothing in the
        // post content will ever resolve to those handlers — so returning
        // early is also semantically correct, not just a defense-in-depth.
        //
        // Divi 5 still ships ET_Builder_Module for back-compat with
        // shortcode-stored content, so this gate works for both Divi 4 and
        // Divi 5.
        if (!class_exists('\\ET_Builder_Module')) {
            $configDone = true;
            if ($forBuilder) {
                $builderDone = true;
            }
            return;
        }

        // Guard: widgets table must exist (first install / migration not yet run).
        global $wpdb;
        $table = $wpdb->prefix . 'wpos_widgets';
        $tableExists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) === $table;
        if (!$tableExists) {
            return;
        }

        // Pull active widget definitions.
        try {
            $ewb = \WPOS\Core\Plugin::instance();
            $repository = $ewb->get(\WPOS\Database\WidgetRepository::class);
            $widgets = $repository->getAll();
        } catch (\Throwable $e) {
            return;
        }

        if (empty($widgets)) {
            $configDone = true;
            if ($forBuilder) {
                $builderDone = true;
            }
            return;
        }

        // Phase 1 — always populate configMap and mint subclasses.
        $minted = [];
        foreach ($widgets as $definition) {
            if (!$definition->isActive()) {
                continue;
            }

            $name = $definition->getName();
            if (empty($name)) {
                continue;
            }

            // Use the canonical helper which sanitizes AND strips a leading
            // `wpc_` prefix from the widget name — so widgets literally named
            // `wpc_navbar` mint as `et_pb_wpc_navbar` (not `et_pb_wpc_wpc_navbar`)
            // and the BB MCP element-tree `type:"wpc_navbar"` resolves naturally.
            $safeName = WposDiviModule::widgetNameToSafeName($name);
            if (empty($safeName)) {
                continue;
            }

            $slug = 'et_pb_wpc_' . $safeName;

            // Always populate configMap so render() can resolve the slug
            // even on requests where et_builder_ready doesn't fire.
            WposDiviModule::registerWidgetConfig($slug, $definition);

            // Register a thin shortcode handler for this slug. This is what
            // makes [et_pb_wpc_*] resolve on public renders without having
            // to eagerly instantiate the full ET_Builder_Module subclass
            // (which breaks Divi's Visual Builder bootstrap — see
            // WposDiviModule::shortcodeRender for the full story).
            //
            // When et_builder_ready later fires (Phase 2B below), Divi's
            // ET_Builder_Module::__construct calls add_shortcode again with
            // the same slug; WordPress overwrites our thin handler with
            // Divi's bound [$module, 'render'] callback. Output is identical
            // because both paths delegate to DiviModuleRenderer::render.
            if (!shortcode_exists($slug)) {
                add_shortcode($slug, [WposDiviModule::class, 'shortcodeRender']);
            }

            $minted[] = ['safeName' => $safeName, 'slug' => $slug];
        }

        $configDone = true;

        // Phase 2A — Divi 5 block registration. Runs whenever the WP block
        // registry exists, regardless of $forBuilder, because public Divi 5
        // page renders go through render_block (not do_shortcode) and don't
        // care whether the visual builder is loading.
        if (function_exists('register_block_type')) {
            self::registerDivi5Blocks($minted);
        }

        // Phase 2B — only on et_builder_ready (or init pri 11 with $forBuilder=true):
        // bind each widget to a Divi 4 slot class and instantiate it so Divi
        // registers them as available modules in its module library AND
        // add_shortcode fires for the [et_pb_wpc_*] tag. ET_Builder_Module
        // existence is already enforced by the early-return guard at the top
        // of register(), so we don't re-check it here.
        if (!$forBuilder) {
            return;
        }

        // Each widget gets one of the pre-declared slot classes
        // (Stubs/DiviModuleSlotNNN, see DiviModuleSlots): a distinct class per
        // widget, so Divi's per-class module state stays per-widget, without
        // declaring classes at runtime. Widgets beyond the pool size are
        // logged and skipped here; their shortcodes still render through the
        // thin handler registered in Phase 1.
        $slots = DiviModuleSlots::allocate(array_column($minted, 'safeName'));

        foreach ($minted as $entry) {
            $safeName = $entry['safeName'];
            $slug     = $entry['slug'];

            if (!isset($slots[$safeName])) {
                continue;
            }
            $fqcn = DiviModuleSlots::className($slots[$safeName]);

            if (isset(self::$instantiated[$fqcn]) || !class_exists($fqcn)) {
                continue;
            }
            DiviModuleSlots::bind($fqcn, $slug);

            // Instantiate the slot class so Divi auto-registers it via
            // ET_Builder_Element's constructor side-effects.
            new $fqcn(['slug' => $slug]);
            self::$instantiated[$fqcn] = true;
        }

        $builderDone = true;
    }

    /**
     * Register every active EWB widget as a native Divi 5 block.
     *
     * Block name: divi/wpc-<safe-name>  (kebab-case per WP convention)
     * Render callback: delegates to DiviModuleRenderer so widget HTML is
     * byte-identical to the Divi 4 path.
     *
     * @param array $minted Output of Phase 1 — [{safeName, slug}, …]
     */
    private static function registerDivi5Blocks(array $minted): void {
        foreach ($minted as $entry) {
            $safeName = $entry['safeName'];
            $shortcodeSlug = $entry['slug']; // e.g. et_pb_wpc_hero — needed by renderer

            if (isset(self::$registeredBlocks[$safeName])) {
                continue;
            }

            // Block names follow kebab-case per WP convention; widget safeName
            // is snake_case → swap underscores for hyphens to derive the slug.
            $blockSlug = 'wpc-' . str_replace('_', '-', $safeName);
            $blockName = 'divi/' . $blockSlug;

            // Skip if WP already knows this block (defensive — avoids
            // _doing_it_wrong notices on repeat init fires).
            if (\WP_Block_Type_Registry::get_instance()->is_registered($blockName)) {
                self::$registeredBlocks[$safeName] = true;
                continue;
            }

            register_block_type($blockName, [
                'render_callback' => static function ($attrs, $content) use ($shortcodeSlug) {
                    $definition = WposDiviModule::getWidgetConfig($shortcodeSlug);
                    if (!$definition) {
                        return '<!-- WPOS widget definition not found for: ' . esc_html($shortcodeSlug) . ' -->';
                    }
                    $props = is_array($attrs) ? $attrs : [];
                    return DiviModuleRenderer::render($shortcodeSlug, $props, $definition, $content);
                },
                // No `attributes` schema — Divi 5 stores all widget control
                // values as raw block attrs, mirroring how the Divi 4 path
                // treats shortcode attrs as a flat dict. Schema would force
                // us to enumerate every widget's controls at register time,
                // which doesn't compose with WPOS's user-defined widgets.
                // (Block attrs without a declared schema are still passed
                // through render_block.)
            ]);

            self::$registeredBlocks[$safeName] = true;
        }
    }
}
