<?php
/**
 * Main Plugin Class
 *
 * @package WPOS
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

use WPOS\Preview\PreviewBridgeGuard;
use WPOS\Widget\WidgetRegistry;
use WPOS\Widget\WidgetFactory;
use WPOS\Template\TwigEngine;
use WPOS\Template\TemplateRenderer;
use WPOS\Template\ConditionalWidgetAssets;
use WPOS\DataSource\DataSourceRegistry;
use WPOS\Database\WidgetRepository;
use WPOS\Database\WidgetSeeder;
use WPOS\Database\Migrator;
use WPOS\Database\MigrationManager;
use WPOS\Admin\AdminMenu;
use WPOS\Admin\AjaxHandler;
use WPOS\VisualEditor\VisualEditorController;
use WPOS\VisualEditor\TemplateMapper;
use WPOS\VisualEditor\InstanceOverrideHandler;
use WPOS\VisualEditor\TwigParser;
use WPOS\Chat\Settings as ChatSettings;
use WPOS\Chat\Api as ChatApi;
use WPOS\Chat\ComposioApi;
use WPOS\Chat\HostingApi;
use WPOS\Chat\SettingsApi;
use WPOS\Chat\SkillsApi;
use WPOS\Chat\HandoffLiveReload;
use WPOS\Chat\HandoffSubPermissionGate;
use WPOS\Admin\ReactChatPage;
use WPOS\AcfMcp\AcfHttpEndpoint;
use WPOS\SiteMcp\SiteMcpEndpoint;
use WPOS\SiteMcp\McpAccessApi;
use WPOS\Abilities\AbilitiesApi;
use WPOS\Introspect\IntrospectApi;
use WPOS\BuilderBridge\Rest\BridgeEndpoints as BuilderBridgeEndpoints;
use WPOS\BuilderBridge\Divi\DiviModuleRegistry as BuilderBridgeDiviModuleRegistry;
use WPOS\WpMcp\CptTemplateLoader;
use WPOS\WpMcp\PageTemplateRegistrar;
use WPOS\WpMcp\SiteHeaderFooter;
use WPOS\WpMcp\NotFoundPage;
use WPOS\Rest\ReferenceEndpoints;
use WPOS\Rest\WidgetEndpoints;
use WPOS\Rest\WcTemplateEndpoints;
use WPOS\Rest\WpEndpoints;
use WPOS\Rest\SnippetEndpoints;
use WPOS\Rest\FileEditorEndpoints;
use WPOS\Rest\HealthEndpoints;
use WPOS\Rest\ElementorUltraEndpoints;
use WPOS\Rest\ElementorEngineEndpoints;
use WPOS\Rest\GutenbergEngineEndpoints;
use WPOS\Rest\TemplatePartMtimeEndpoints;
use WPOS\Rest\UserEndpoints;
use WPOS\Rest\ImageEndpoints;
use WPOS\Rest\OptionsEndpoints;
use WPOS\Rest\PostMetaEndpoints;
use WPOS\Rest\OptimizationEndpoints;
use WPOS\Rest\SeoEndpoints;
use WPOS\Seo\SeoFrontend;
use WPOS\Seo\MetaBoxRenderer;
use WPOS\Seo\SitemapProvider;
use WPOS\Seo\RobotsManager;
use WPOS\Seo\LlmsTxtGenerator;
use WPOS\Database\SnippetRepository;
use WPOS\WooCommerce\TemplateOverrideRegistry as WcTemplateOverrideRegistry;
use WPOS\WooCommerce\TemplateLoader as WcTemplateLoader;
use WPOS\Snippet\SnippetExecutor;
use WPOS\Snippet\OneShotExecutor;
use WPOS\Database\SnippetRunRepository;
use WPOS\Gutenberg\GutenbergRegistry;
use WPOS\Gutenberg\GutenbergControlMapper;
use WPOS\Gutenberg\PatternRegistry;
use WPOS\Gutenberg\ThemeJsonProvider;
use WPOS\Gutenberg\TemplatePartProvider;
use WPOS\Rest\GutenbergEndpoints;
use WPOS\Rest\ThemeEndpoints;
use WPOS\Rest\ComponentEndpoints;
use WPOS\Rest\TemplateEndpoints;
use WPOS\Rest\BundleEndpoints;
use WPOS\Cache\CacheInvalidation;
use WPOS\Theme\ThemeRepository;
use WPOS\Theme\ThemeProvider;
use WPOS\Component\ComponentRepository;
use WPOS\Update\UpdateChecker;

/**
 * Plugin singleton class
 */
final class Plugin {

    /**
     * Singleton instance
     */
    private static ?Plugin $instance = null;

    /**
     * Dependency injection container
     */
    private Container $container;

    /**
     * Get singleton instance
     */
    public static function instance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Get a service from the container
     */
    public function get(string $class): object {
        return $this->container->get($class);
    }

    /**
     * What the `wpos_widget_updated` listener does: a widget created,
     * changed or deleted mid-request must reach whichever registration hook
     * fires next, so every per-request memo of the widget table goes — the
     * registry's active-widget list, the shared repository's in-memory
     * cache (the persistent one was already cleared by whoever wrote), and
     * the atomic registry's record of which widgets this request has
     * already checked.
     */
    public static function forgetWidgetState(WidgetRegistry $registry, WidgetRepository $repository): void {
        $registry->forgetActiveWidgets();
        $repository->forgetInMemory();
        \WPOS\Widget\Atomic::registry()->forgetChecked();
    }

    /**
     * Private constructor
     */
    private function __construct() {
        $this->container = new Container();
        $this->registerServices();
        $this->initHooks();
    }

    /**
     * Register services in the container
     */
    private function registerServices(): void {
        // Core services
        $this->container->singleton(TwigEngine::class, function() {
            return new TwigEngine();
        });

        $this->container->singleton(WidgetRepository::class, function() {
            return new WidgetRepository();
        });

        $this->container->singleton(DataSourceRegistry::class, function() {
            return new DataSourceRegistry();
        });

        $this->container->singleton(WidgetFactory::class, function() {
            return new WidgetFactory();
        });

        $this->container->singleton(TemplateRenderer::class, function() {
            $renderer = new TemplateRenderer(
                $this->get(TwigEngine::class),
                $this->get(DataSourceRegistry::class)
            );

            // Inject visual editor dependencies if available
            // These are set after creation to avoid circular dependencies
            add_action('init', function() use ($renderer) {
                if ($this->container->has(TemplateMapper::class)) {
                    $renderer->setTemplateMapper($this->get(TemplateMapper::class));
                }
                if ($this->container->has(InstanceOverrideHandler::class)) {
                    $renderer->setOverrideHandler($this->get(InstanceOverrideHandler::class));
                }
            }, 5);

            return $renderer;
        });

        $this->container->singleton(WidgetRegistry::class, function() {
            return new WidgetRegistry(
                $this->get(WidgetRepository::class),
                $this->get(WidgetFactory::class)
            );
        });

        // Admin services
        $this->container->singleton(AdminMenu::class, function() {
            return new AdminMenu();
        });

        $this->container->singleton(AjaxHandler::class, function() {
            return new AjaxHandler(
                $this->get(WidgetRepository::class)
            );
        });

        $this->container->singleton(WidgetSeeder::class, function() {
            return new WidgetSeeder(
                $this->get(WidgetRepository::class)
            );
        });

        // ACF MCP HTTP endpoint
        $this->container->singleton(AcfHttpEndpoint::class, function() {
            return new AcfHttpEndpoint();
        });

        // Site MCP endpoint — the owner's own agents drive the site through it.
        $this->container->singleton(SiteMcpEndpoint::class, function() {
            return new SiteMcpEndpoint();
        });

        // wp-introspect REST endpoints (host introspection for wp-introspect MCP)
        $this->container->singleton(IntrospectApi::class, function() {
            return new IntrospectApi();
        });

        // Reference data REST endpoints (for backend MCP servers)
        $this->container->singleton(ReferenceEndpoints::class, function() {
            return new ReferenceEndpoints();
        });

        // Widget REST endpoints (thin API for backend MCP servers)
        $this->container->singleton(WidgetEndpoints::class, function() {
            return new WidgetEndpoints();
        });

        // WordPress REST endpoints (thin API for backend MCP servers - pages, posts, elementor, CPT templates)
        $this->container->singleton(WpEndpoints::class, function() {
            return new WpEndpoints();
        });

        // User REST endpoints (thin API for backend MCP servers - user CRUD, roles, meta)
        $this->container->singleton(UserEndpoints::class, function() {
            return new UserEndpoints();
        });

        // Image REST endpoints (thin API for backend MCP servers - image optimization)
        $this->container->singleton(ImageEndpoints::class, function() {
            return new ImageEndpoints();
        });

        // Options REST endpoints (thin API for backend MCP servers - wp_options management)
        $this->container->singleton(PostMetaEndpoints::class, function() {
            return new PostMetaEndpoints();
        });

        $this->container->singleton(OptionsEndpoints::class, function() {
            return new OptionsEndpoints();
        });

        // Optimization REST endpoints (dashboard, pagespeed)
        $this->container->singleton(OptimizationEndpoints::class, function() {
            return new OptimizationEndpoints();
        });

        // WooCommerce template override registry + runtime loader.
        $this->container->singleton(WcTemplateOverrideRegistry::class, function() {
            return new WcTemplateOverrideRegistry();
        });

        $this->container->singleton(WcTemplateLoader::class, function() {
            return new WcTemplateLoader(
                $this->get(WcTemplateOverrideRegistry::class),
                $this->get(TwigEngine::class)
            );
        });

        $this->container->singleton(WcTemplateEndpoints::class, function() {
            return new WcTemplateEndpoints(
                $this->get(WcTemplateOverrideRegistry::class),
                $this->get(TwigEngine::class)
            );
        });

        // Snippet services
        $this->container->singleton(SnippetRepository::class, function() {
            return new SnippetRepository();
        });

        $this->container->singleton(SnippetRunRepository::class, function() {
            return new SnippetRunRepository();
        });

        if (Edition::allows('php_exec')) {
            $this->container->singleton(SnippetExecutor::class, function() {
                return new SnippetExecutor(
                    $this->get(SnippetRepository::class),
                    $this->get(SnippetRunRepository::class)
                );
            });

            $this->container->singleton(OneShotExecutor::class, function() {
                return new OneShotExecutor(
                    $this->get(SnippetRunRepository::class)
                );
            });
        }

        $this->container->singleton(SnippetEndpoints::class, function() {
            return new SnippetEndpoints();
        });

        if (Edition::allows('file_editor')) {
            $this->container->singleton(FileEditorEndpoints::class, function() {
                return new FileEditorEndpoints();
            });
        }

        // Gutenberg services
        $this->container->singleton(GutenbergControlMapper::class, function() {
            return new GutenbergControlMapper();
        });

        $this->container->singleton(GutenbergRegistry::class, function() {
            return new GutenbergRegistry(
                $this->get(WidgetRepository::class),
                $this->get(GutenbergControlMapper::class),
                $this->get(TemplateRenderer::class),
                $this->get(DataSourceRegistry::class)
            );
        });

        $this->container->singleton(GutenbergEndpoints::class, function() {
            return new GutenbergEndpoints();
        });

        // Gutenberg FSE services
        $this->container->singleton(PatternRegistry::class, function() {
            return new PatternRegistry($this->get(WidgetRepository::class));
        });

        $this->container->singleton(ThemeJsonProvider::class, function() {
            return new ThemeJsonProvider(
                $this->get(ThemeRepository::class)
            );
        });

        $this->container->singleton(TemplatePartProvider::class, function() {
            return new TemplatePartProvider();
        });

        // Health check endpoints
        $this->container->singleton(TemplatePartMtimeEndpoints::class, function() {
            return new TemplatePartMtimeEndpoints();
        });

        $this->container->singleton(HealthEndpoints::class, function() {
            return new HealthEndpoints();
        });

        $this->container->singleton(ElementorUltraEndpoints::class, function() {
            return new ElementorUltraEndpoints();
        });

        $this->container->singleton(ElementorEngineEndpoints::class, function() {
            return new ElementorEngineEndpoints();
        });

        $this->container->singleton(GutenbergEngineEndpoints::class, function() {
            return new GutenbergEngineEndpoints();
        });

        // Error tracking (diagnostics)
        $this->container->singleton(\WPOS\Diagnostics\ErrorTracker::class, function() {
            return new \WPOS\Diagnostics\ErrorTracker();
        });

        // Cache invalidation (performance optimization)
        $this->container->singleton(CacheInvalidation::class, function() {
            return new CacheInvalidation();
        });

        // Theme services (Design System Framework)
        $this->container->singleton(ThemeRepository::class, function() {
            return new ThemeRepository();
        });

        $this->container->singleton(ThemeProvider::class, function() {
            return new ThemeProvider();
        });

        $this->container->singleton(ThemeEndpoints::class, function() {
            return new ThemeEndpoints();
        });

        // Component services (Design System Framework)
        $this->container->singleton(ComponentRepository::class, function() {
            return new ComponentRepository();
        });

        $this->container->singleton(ComponentEndpoints::class, function() {
            return new ComponentEndpoints();
        });

        // Template REST endpoints (Design System Framework - headers, footers, etc.)
        $this->container->singleton(TemplateEndpoints::class, function() {
            return new TemplateEndpoints();
        });

        // Bundle export/import REST endpoints
        $this->container->singleton(BundleEndpoints::class, function() {
            return new BundleEndpoints();
        });

        // SEO Engine services
        $this->container->singleton(SeoEndpoints::class, function() {
            return new SeoEndpoints();
        });

        $this->container->singleton(SeoFrontend::class, function() {
            return new SeoFrontend();
        });

        $this->container->singleton(MetaBoxRenderer::class, function() {
            return new MetaBoxRenderer();
        });

        $this->container->singleton(SitemapProvider::class, function() {
            return new SitemapProvider();
        });

        $this->container->singleton(RobotsManager::class, function() {
            return new RobotsManager();
        });

        $this->container->singleton(LlmsTxtGenerator::class, function() {
            return new LlmsTxtGenerator();
        });

        // Plugin Update Checker (auto-updates from WPOS API)
        if (Edition::allows('self_updater')) {
            $this->container->singleton(UpdateChecker::class, function() {
                return new UpdateChecker();
            });
        }

        // CPT Template Loader (hooks into template_include for CPT single/archive pages)
        $this->container->singleton(CptTemplateLoader::class, function() {
            return new CptTemplateLoader();
        });

        // Page Template Registrar (WPOS Full Width template — no Elementor dependency)
        $this->container->singleton(PageTemplateRegistrar::class, function() {
            return new PageTemplateRegistrar();
        });

        // Site-wide Header/Footer (renders global header/footer on all pages)
        $this->container->singleton(SiteHeaderFooter::class, function() {
            return new SiteHeaderFooter();
        });

        // Site 404 page (PG-036: an assigned page rendered on 404s, status kept)
        $this->container->singleton(NotFoundPage::class, function() {
            return new NotFoundPage();
        });

        // Visual Editor services
        $this->container->singleton(TemplateMapper::class, function() {
            return new TemplateMapper();
        });

        $this->container->singleton(InstanceOverrideHandler::class, function() {
            return new InstanceOverrideHandler();
        });

        $this->container->singleton(TwigParser::class, function() {
            return new TwigParser();
        });

        $this->container->singleton(VisualEditorController::class, function() {
            return new VisualEditorController(
                $this->get(WidgetRepository::class),
                $this->get(TemplateMapper::class)
            );
        });
    }

    /**
     * Initialize WordPress hooks
     */
    private function initHooks(): void {
        // Ability gates: open the plugin switches the owner asked for at
        // plugins_loaded priority 0, before any plugin reads them on init.
        \WPOS\Abilities\Providers\Loader::init();

        // Elementor 4.3: edits to a published page are staged as an autosave that
        // its own publish ability never merges. Promote them, and flag stale reads.
        // These hooks serve callers outside the engine (Elementor's MCP, the Abilities
        // API); the engine reaches the same fixes through ElementorWrites::around()
        // (spec/elementor-engine 09 §3), and the hooks stand aside while it runs.
        \WPOS\Abilities\Fixes\ElementorStaging::init();
        \WPOS\Abilities\Fixes\ElementorWrites::init();

        // Undo ledger: capture the prior value of agent writes, restore by run id.
        \WPOS\Undo\UndoApi::init();
        // Gutenberg Engine Abilities door: wpos/gb-* (spec/gutenberg-engine/06 §2), registered
        // only while the flag wpos_gb_engine is on and the Abilities API exists.
        \WPOS\Abilities\GutenbergAbilities::init();
        // Gutenberg Engine editor runtime page admin-post.php?action=wpos_gb_runtime and its chat SPA host
        // (spec/gutenberg-engine/02 §5); hooks only, the page answers 403 without a gb-runtime token.
        (new \WPOS\GutenbergEngine\Validate\RuntimeScreen())->register();
        // EWB #668 block schema: invalidation hooks and the block.json registration collector (before init,
        // where blocks register), and the passive editor capture of wp.blocks.getBlockTypes() for administrators.
        \WPOS\Gutenberg\BlockSchema::register();
        \WPOS\Gutenberg\BlockSchemaCapture::register();
        // Gutenberg Engine section styles (spec/gutenberg-engine/02 §6.6): the live registrations of option
        // wpos_gb_block_styles on init, whatever the engine flag, so published styles keep rendering.
        (new \WPOS\GutenbergEngine\Kit\SectionStyles())->register();
        // gb_theme (spec/gutenberg-engine/01 §9): the style.css header that marks a WPOS child theme.
        \WPOS\GutenbergEngine\Theme\ChildTheme::register();
        \WPOS\Rest\NoStoreHeaders::init();
        // PG-095: owner switch that keeps the user list from visitors (off by default).
        \WPOS\Security\UserListPrivacy::init();

        // SVGs uploaded through WordPress's own uploaders (Media Library, ACF,
        // any wp_handle_upload/sideload) are sanitised whoever allowed the
        // type; the opt-in "Allow SVG uploads" setting allows it (PG-046).
        \WPOS\Security\SvgUploads::init();

        // `wp wpos-svg scan [--fix]`: rescan SVGs stored before the upload
        // sanitiser (PG-046). WP-CLI runtime only.
        if (defined('WP_CLI') && \WP_CLI && class_exists('\WP_CLI')) {
            \WP_CLI::add_command('wpos-svg', \WPOS\Security\SvgRescanCommand::class);
        }

        // Fonts Library: render uploaded fonts (front end) + make them usable in
        // Elementor. A single stateless helper reads the wp_font_face posts we
        // registered and emits their @font-face CSS / adds them to Elementor's
        // font picker. Stateless, so a plain `new` is fine here.
        $fontLibrary = new \WPOS\Fonts\FontLibrary();
        add_action('wp_enqueue_scripts', [$fontLibrary, 'enqueueFontFaces']);
        add_action('enqueue_block_assets', [$fontLibrary, 'enqueueFontFaces']);

        // Elementor hooks (only if Elementor is loaded)
        if (did_action('elementor/loaded')) {
            add_action('elementor/widgets/register', [$this, 'registerWidgets']);
            // Compound compiled widgets (a multi-field repeater as a real
            // child element, see AtomicCompiler) are Elementor *elements*, not
            // widgets, and elements_registered is the hook Elementor fires for
            // those — separate from elementor/widgets/register above.
            add_action('elementor/elements/elements_registered', [$this, 'registerCompoundElements']);
            // The active-widget list both hooks above share is memoized per
            // request; a widget created, changed or deleted mid-request (an
            // MCP batch runs tools in-process) has to reach whichever of the
            // two hooks fires after it.
            // The shared repository's in-memory cache too: the REST routes
            // write through a repository instance of their own, which has
            // already cleared the persistent cache, so this one would
            // otherwise go on returning the definition from before the write
            // — and wpos_update_widget_code would report the old compile as
            // the widget's status. Memory only: repeating the persistent
            // delete here would only add queries.
            add_action('wpos_widget_updated', function () {
                self::forgetWidgetState($this->get(WidgetRegistry::class), $this->get(WidgetRepository::class));
            });
            add_action('elementor/elements/categories_registered', [$this, 'registerCategories']);
            if (\WPOS\Core\Edition::allows('atomic_widgets') && class_exists(\WPOS\Widget\Atomic\CompilerNotice::class)) {
                $this->registerAtomicCommand();
                if (is_admin()) {
                    \WPOS\Widget\Atomic\CompilerNotice::register();
                }
            }
            add_action('elementor/frontend/after_enqueue_styles', [$this, 'enqueueFrontendStyles']);
            add_action('elementor/frontend/after_enqueue_styles', [$this, 'enqueueWireframeKit']);
            add_action('elementor/init', [$this, 'initVisualEditor']);

            /* A page can reference a widget this install cannot build — the
               row came across in a migration and the widget did not, or it is
               deactivated. Elementor skips such an element in silence, so the
               page renders its containers and nothing in them. Front end only:
               the editor reports an unbuildable element itself. */
            if (!is_admin()) {
                \WPOS\Elementor\MissingWidgetNotice::register();
            }
            // Our uploaded fonts: render them in the Elementor editor/preview and
            // list them in Elementor's font picker (works without Elementor Pro).
            add_action('elementor/frontend/after_enqueue_styles', [$fontLibrary, 'enqueueFontFaces']);
            add_action('elementor/editor/after_enqueue_styles', [$fontLibrary, 'enqueueFontFaces']);
            add_filter('elementor/fonts/groups', [$fontLibrary, 'registerElementorFontGroup']);
            add_filter('elementor/fonts/additional_fonts', [$fontLibrary, 'registerElementorFonts']);
        }

        // `use_wpos` defaults to edit_posts unless set per user — everywhere,
        // not only in wp-admin: the chat REST routes check it too.
        add_filter('user_has_cap', [AdminMenu::class, 'grantWposByDefault']);

        // `wp wpos-snippets key-recovery [--apply]`: re-enable PHP snippets the
        // pre-PG-001 encryption-key bug auto-disabled, once their code reads again.
        if (defined('WP_CLI') && \WP_CLI && class_exists('\WP_CLI')) {
            if (Edition::allows('php_exec')) {
                \WP_CLI::add_command('wpos-snippets key-recovery', \WPOS\Snippet\KeyChangeRecovery::class);
            }
            // `wp wpos-snippets delete-unreadable [--apply]` (PG-100).
            \WP_CLI::add_command('wpos-snippets delete-unreadable', \WPOS\Snippet\UnreadableSnippetsCommand::class);
        }

        // PG-100: re-encryption after a key change runs from WP-Cron (20 s slices)
        // or a short slice (2.5 s) of an administrator's wp-admin page load; never
        // inside a visitor's request, admin-ajax/heartbeat or REST (those schedule).
        add_action(\WPOS\Chat\Security::REKEY_CRON_HOOK, [\WPOS\Chat\Security::class, 'runScheduledReencrypt']);
        add_action('admin_init', [\WPOS\Chat\Security::class, 'reencryptOnAdminInit']);
        // Elementor Ultra is retired (spec/elementor-engine 09 §3): the one-time revocation of the
        // Application Passwords its provisioning issued also runs for sites that only see wp-admin traffic.
        add_action('admin_init', [ElementorUltraEndpoints::class, 'maybeRetire']);

        // Admin hooks
        if (is_admin()) {
            // Pre-rename admin URLs (?page=wpcursor-*) -> the wpos* slugs, query args kept.
            \WPOS\Admin\LegacySlugRedirect::register();

            // Redirect ?page=wpos-settings → React panel BEFORE admin_header.php
            // outputs anything; once chrome flushes, wp_safe_redirect can't work.
            // Phase 10.1 of the React settings sunset.
            add_action('admin_init', [AdminMenu::class, 'maybeRedirectSettingsToReact'], 1);

            // A locked request for a WPOS page handoff hides lands on the lock
            // screen rather than WP's "not allowed" wall — the lock screen is
            // the only route back in. Same pre-chrome reason for priority 1.
            //
            // admin_init is the FALLBACK, not the main hook: WP checks page
            // access from wp-admin/includes/menu.php, which fires `admin_menu`
            // at line 168 and then wp_die()s the unregistered slug at line 375
            // — all of it inside the `require menu.php` on line 163 of
            // wp-admin/admin.php, twenty lines before admin_init runs. So the
            // redirect has to be in the tail of admin_menu itself; the pages
            // handoff hides are never registered, and nothing hooked to
            // admin_init would ever get to speak. Priority PHP_INT_MAX to land
            // after registerAdminMenu below has finished registering.
            add_action('admin_menu', [AdminMenu::class, 'maybeRedirectHandoffHiddenPages'], PHP_INT_MAX);
            add_action('admin_init', [AdminMenu::class, 'maybeRedirectHandoffHiddenPages'], 1);

            // Backstop for any WPOS page that still reaches WP's 403 — a slug
            // the redirect above does not know about, or a capability filter
            // on the site. Fires immediately before wp_die(), so a handed-over
            // site is never left on a wall with no route to the lock screen.
            add_action('admin_page_access_denied', [AdminMenu::class, 'rescueAccessDenied']);

            // The one-time handoff tokens have already been spent by the time
            // anything renders; take them out of the address bar rather than
            // leave a credential on screen and in browser history.
            add_action('admin_head', [AdminMenu::class, 'stripHandoffTokensFromUrl']);

            // The site's encryption key changed under encrypted data (PG-001):
            // tell the administrator, and let them accept the new key.
            \WPOS\Chat\EncryptionKeyNotice::register();

            add_action('admin_menu', [$this, 'registerAdminMenu']);
            add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
            add_action('admin_enqueue_scripts', [$this, 'enqueueWireframeKit']);

            // AJAX handlers
            $this->get(AjaxHandler::class)->init();
        }

        // Frontend UI libraries for all pages with widgets (non-Elementor)
        add_action('wp_enqueue_scripts', [$this, 'maybeEnqueueWidgetLibraries']);

        /* Preview tokens: let a WPOS agent render ONE unpublished post as a
           logged-out visitor, so work can be checked before it is published
           rather than published in order to be checkable. Registers only when
           the query parameter is present, so a normal request pays nothing.
           This is NOT an autologin - read the class header before changing it. */
        \WPOS\Security\PreviewToken::register();

        /* No admin bar inside the chat's same-origin page-preview iframe —
           otherwise it paints until the chat UI strips it client-side. */
        \WPOS\Chat\PreviewFrameAdminBar::register();

        /* A widget's CSS and JS once per page, not once per instance (PG-015):
           a front-end output buffer drops repeated shared blocks. */
        \WPOS\Template\WidgetAssetDedupe::register();

        /* The utility sheet and the Wireframe Kit only on public pages that use
           them (PG-016, PG-017); option/filter switches to force them on or off. */
        ConditionalWidgetAssets::register();

        /* Files attached in WPOS chat stay private until they are placed on
           the site (PG-062): publish one when saved content, Elementor data or
           a featured image uses it, and list private ones to editors only. */
        \WPOS\Security\ChatAttachmentPrivacy::register();

        // Wireframe Kit stylesheet for AI-generated wireframe widgets.
        // enqueue_block_assets loads it into both the front end and the
        // Gutenberg editor canvas iframe; wp_enqueue_scripts also covers
        // page-builder pages that render no blocks.
        add_action('wp_enqueue_scripts', [$this, 'enqueueWireframeKit']);
        add_action('enqueue_block_assets', [$this, 'enqueueWireframeKit']);

        // Preview bridge for chat preview panel (postMessage commands)
        add_action('wp_footer', [$this, 'maybeInjectPreviewBridge']);
        add_filter('wp_headers', [$this, 'addFrameAncestorsHeader'], 10, 2);

        // Handoff flipped from the dashboard is a server-side option write, so
        // admin pages already open keep showing the state from before it. This
        // makes them reload once the flag moves. Registered outside the
        // is_admin() block above because the option-change hooks that bump the
        // stamp must be listening on REST requests, which is where the push
        // lands; the watcher itself only prints in wp-admin.
        HandoffLiveReload::register();

        // Server side of the handoff sub-permissions (Delete files, Edit code,
        // Create & edit skills) — the routes behind each toggle, not just its button.
        HandoffSubPermissionGate::register();

        // Files kept beside an optimized image (old format, backup) go with the
        // attachment, wherever it is deleted from (PG-061).
        ImageEndpoints::registerCleanupHooks();

        // Run migrations if needed
        add_action('admin_init', [$this, 'checkMigrations']);

        // Schedule revision cleanup cron job
        add_action('init', [$this, 'scheduleRevisionCleanup']);
        add_action('wpos_daily_cleanup', [$this, 'cleanupOldRevisions']);
        add_action('wpos_daily_cleanup', [$this, 'pruneSnippetRuns']);

        // Custom widget registration hook for developers
        add_action('init', [$this, 'fireWidgetRegistrationHook'], 20);

        // Register REST API endpoints (deferred to rest_api_init to avoid early instantiation)
        add_action('rest_api_init', function() {
            // Register ACF MCP HTTP endpoint (REST API)
            $this->get(AcfHttpEndpoint::class)->register();

            // Register the site MCP endpoint (wpcursor-ewb/v1/mcp): bearer-token
            // access for the owner's own AI agents, gated on licence + credits.
            $this->get(SiteMcpEndpoint::class)->register();

            // Register wp-introspect REST endpoints (read-only host introspection
            // for the wp-introspect MCP — diagnostics, fs-list/read, db-schema/query,
            // log-tail). Booted right after AcfHttpEndpoint per
            // docs/introspect-rest-contract.md.
            $this->get(IntrospectApi::class)->register();

            // Register Reference data REST endpoints (for backend MCP servers)
            $this->get(ReferenceEndpoints::class)->register();

            // Register Widget REST endpoints (thin API for backend MCP servers)
            $this->get(WidgetEndpoints::class)->register();

            // Register WooCommerce template override REST endpoints
            $this->get(WcTemplateEndpoints::class)->register();

            // Per-route WordPress capability gate for the non-content routes
            (new \WPOS\Rest\RouteCapabilityGate())->register();

            // Register WordPress REST endpoints (thin API for backend MCP servers)
            $this->get(WpEndpoints::class)->register();

            // Register User REST endpoints (thin API for backend MCP servers)
            $this->get(UserEndpoints::class)->register();

            // Register Snippet REST endpoints
            $this->get(SnippetEndpoints::class)->register();

            // Register File Editor REST endpoints
            if (Edition::allows('file_editor')) {
                $this->get(FileEditorEndpoints::class)->register();
            }

            // Register Gutenberg REST endpoints
            $this->get(GutenbergEndpoints::class)->register();

            // Register Health check endpoints
            $this->get(HealthEndpoints::class)->register();

            // Elementor Ultra is retired (09 §3): registers no route; revokes once the
            // Application Passwords its provisioning issued.
            $this->get(ElementorUltraEndpoints::class)->register();

            // Elementor Engine REST door: wpcursor-ewb/v2/el/* (spec/elementor-engine/06 §1).
            // Registered on every site; without Elementor every route but
            // /el/status answers el_elementor_inactive.
            $this->get(ElementorEngineEndpoints::class)->register();

            // Gutenberg Engine REST door: wpcursor-ewb/v2/gb/* (spec/gutenberg-engine/06 §1).
            // Registered on every site; while the flag wpos_gb_engine is off every
            // route but /gb/status answers gb_disabled.
            $this->get(GutenbergEngineEndpoints::class)->register();

            // Register template-part file-mtime endpoint (chat UI's
            // Globals tab uses this for "39m ago"-style hover labels on
            // theme-shipped parts that WP doesn't track DB modified for).
            $this->get(TemplatePartMtimeEndpoints::class)->register();

            // Register Image REST endpoints (thin API for backend MCP servers - image optimization)
            $this->get(ImageEndpoints::class)->register();

            // Register Options REST endpoints (thin API for backend MCP servers - wp_options management)
            $this->get(OptionsEndpoints::class)->register();

            // Register Post Meta REST endpoints (thin API for backend MCP servers - wp_postmeta
            // read/write, so meta work never needs a PHP snippet)
            $this->get(PostMetaEndpoints::class)->register();

            // Register Optimization REST endpoints (dashboard, pagespeed)
            $this->get(OptimizationEndpoints::class)->register();

            // Register Theme REST endpoints (Design System Framework)
            $this->get(ThemeEndpoints::class)->register();

            // Register Component REST endpoints (Design System Framework)
            $this->get(ComponentEndpoints::class)->register();

            // Register Template REST endpoints (Design System Framework - headers, footers)
            $this->get(TemplateEndpoints::class)->register();

            // Register Bundle export/import REST endpoints
            $this->get(BundleEndpoints::class)->register();

            // Register SEO REST endpoints (AI-first SEO engine)
            $this->get(SeoEndpoints::class)->register();

            // Register Builder Bridge REST endpoints (Divi 4 + 5 page-builder editing for the builder-bridge MCP)
            BuilderBridgeEndpoints::register();
        });

        // Builder Bridge: register WPOS widgets as Divi modules.
        //
        // Two-phase hook timing:
        //
        //   - `init` priority 11 → register(false): populates configMap,
        //     registers Divi 5 blocks via register_block_type, AND adds a
        //     thin add_shortcode handler per slug (WposDiviModule::
        //     shortcodeRender). This is enough for public page renders
        //     because do_shortcode just needs the tag → callback map.
        //     CRUCIALLY this does NOT instantiate any ET_Builder_Module
        //     subclass — that work is too heavy to run on every request
        //     and races with Divi's Visual Builder React bootstrap.
        //
        //   - `et_builder_ready` → register(true): this fires only when
        //     Divi's Visual Builder is loading (admin VB preview AJAX,
        //     theme builder, etc.). NOW we mint and instantiate the per-
        //     widget ET_Builder_Module subclasses so VB sees them in its
        //     module library. ET_Builder_Module's __construct internally
        //     calls add_shortcode again with the same slug, overwriting
        //     our thin handler with the full ET_Builder_Module-bound one.
        //     Output is byte-identical because both delegate to the same
        //     DiviModuleRenderer.
        //
        // Why init priority 11: Divi loads ET_Builder_Module on `init`
        // priority 9, so by 11 the parent class exists. The `class_exists`
        // guard inside register() makes this a no-op if Divi isn't active.
        //
        // History:
        //   - Pre-v2.1.238: only et_builder_ready hook. Public render of
        //     [et_pb_wpc_*] was empty because no handler registered.
        //   - v2.1.238–v2.1.240: init pri 11 also called register(true),
        //     instantiating 9 ET_Builder_Module subclasses on every
        //     request. Public render worked but Divi VB crashed with
        //     "Cannot read properties of undefined (reading 'window')"
        //     because VB's React tree mounted before ET_FE.stores was
        //     populated — race against our subclass constructor side
        //     effects.
        //   - v2.1.241+: split as documented above. Public render keeps
        //     working (thin shortcode handler), VB stops crashing
        //     (no early instantiation), VB module library still works
        //     (et_builder_ready instantiates them when actually needed).
        add_action('init', static function () {
            BuilderBridgeDiviModuleRegistry::register(false);
        }, 11);
        add_action('et_builder_ready', static function () {
            BuilderBridgeDiviModuleRegistry::register(true);
        }, 10);

        // Builder Bridge: Divi 4 Visual Builder JS bundle.
        //
        // Enqueues divi4-vb-modules.js when the Divi VB is loading the
        // current request, registers a React component for each
        // [et_pb_wpc_*] shortcode slug, and silences Divi's
        // "third party module is not fully compatible" warning by
        // declaring full vb_support. The bundle calls the REST endpoint
        // POST /wpcursor-bridge/v1/divi-render-module to fetch the
        // server-rendered widget HTML on every prop change, then
        // dangerouslySetInnerHTML's it into the VB canvas.
        //
        // Plain ES2015 script — no transpile / build step. Ships in the
        // plugin ZIP at assets/builder-bridge/divi4-vb-modules.js.
        add_action('wp_enqueue_scripts', [$this, 'enqueueDiviVbBundle'], 100);

        // Initialize Snippet Executor (registers hooks and shortcodes)
        add_action('init', [$this, 'initSnippetExecutor'], 5);

        // Initialize CPT Template Loader (for custom single/archive templates)
        add_action('init', [$this, 'initCptTemplateLoader'], 5);

        // Initialize Page Template Registrar (WPOS Full Width template)
        add_action('init', [$this, 'initPageTemplateRegistrar'], 5);

        // Initialize Site-wide Header/Footer (renders on all pages)
        add_action('init', [$this, 'initSiteHeaderFooter'], 5);

        // Initialize the site 404 page (PG-036)
        add_action('init', [$this, 'initNotFoundPage'], 5);

        // Initialize WooCommerce template override loader (no-op if WC inactive)
        add_action('init', [$this, 'initWcTemplateLoader'], 5);

        // Initialize Plugin Update Checker (hooks into WP update system)
        if (Edition::allows('self_updater')) {
            add_action('init', [$this, 'initUpdateChecker'], 1);
        }

        // Initialize Chat components (settings, API, chat page)
        $this->initChat();

        // Initialize Cache Invalidation (performance optimization)
        add_action('init', [$this, 'initCacheInvalidation'], 1);

        // Initialize Theme Provider (Design System - CSS injection)
        add_action('init', [$this, 'initThemeProvider'], 1);

        // Initialize SEO Engine services
        add_action('init', [$this, 'initSeoEngine'], 1);

        // Initialize theme.json bridge (design tokens in editor — priority 1, before blocks)
        add_action('init', [$this, 'initThemeJsonProvider'], 1);

        // Initialize Gutenberg block support
        add_action('init', [$this, 'initGutenberg'], 20);
        add_filter('block_categories_all', [$this, 'registerGutenbergBlockCategory'], 10, 2);
        add_action('enqueue_block_editor_assets', [$this, 'enqueueGutenbergAssets']);

        // Initialize block patterns (after blocks are registered at priority 20)
        add_action('init', [$this, 'initPatternRegistry'], 25);

        // Initialize FSE template parts
        add_action('init', [$this, 'initTemplatePartProvider'], 25);
    }

    /**
     * Initialize Chat components
     */
    private function initChat(): void {
        // Initialize Chat Settings (admin menu, settings page) — always needed
        ChatSettings::init();

        // Initialize Chat API (REST endpoints for licensing and tokens)
        // Routes are conditionally registered inside based on handoff mode
        ChatApi::init();

        // Initialize Composio API (Connectors tab — external integrations).
        // Forwards to backend /api/composio/*. Decoupled from ChatApi so
        // the giant Chat/Api.php doesn't grow further.
        ComposioApi::init();
        HostingApi::init();
        // Email + code sign-in for the onboarding screen (proxies /api/email-login/*).
        \WPOS\Chat\EmailLoginApi::init();

        // Initialize Settings REST API (Phase 1 of React settings sunset).
        // Always registered — read-only routes are available in handoff mode so
        // the unlock UI can still show status. Mutating routes are gated inside.
        SettingsApi::init();

        // Initialize Skills REST API — proxies to backend /api/skills/*.
        // Lets users CRUD their workspace's Claude Code skills from the
        // Skills tab in the right panel.
        SkillsApi::init();

        // AI Agents tab — mint/revoke site MCP tokens, master switch.
        if (\WPOS\Core\Edition::allows('site_mcp')) {
            McpAccessApi::init();
        }
        // Site Agents — visitor-facing AI agents (session issuer, visitor tools,
        // content sync, widget). Inert until an agent is configured.
        \WPOS\SiteAgents\SiteAgents::init();
        // SEO abilities: wpos/seo-rollback (undo) + wpos/verify-render (post-write check).
        \WPOS\Seo\SeoAbilities::init();
        // A reconnect or licence change clears remembered credit verdicts.
        if (\WPOS\Core\Edition::allows('site_mcp')) {
            \WPOS\SiteMcp\CreditMeter::registerHooks();
        }

        // OAuth 2.1 for hosted assistants (ChatGPT, Claude.ai): discovery,
        // dynamic client registration, consent page, token exchange.
        if (\WPOS\Core\Edition::allows('site_mcp')) {
            \WPOS\SiteMcp\OAuth\OAuthServer::init();
        }

        // Abilities page — the WordPress Abilities API catalog, grouped, with
        // the owner's per-ability switches and the recent-run log.
        AbilitiesApi::init();

        /* Site content transfer — the WordPress half of a site licence key.
           One route, and the backend is its only caller (MCP-API-key auth): it
           reads this site's pages, snippets, components and templates so a site
           licence key pasted elsewhere arrives with the work, not just the
           history of it. Registered unconditionally — the destination may be
           mid-activation and the source is only ever read. */
        \WPOS\Chat\TransferApi::registerRoutesOnInit();

        /* The full-site migration: the direct database and filesystem clone
           that replaced the entity-level transfer above. Registered on the same
           unconditional terms and for the same reason — either side of a
           migration may be mid-activation, and every route it adds is either
           read-only against the strongest credential the product has (the
           source's export ops) or gated on `manage_options` (the
           destination's). See Chat\Migration\Api. */
        \WPOS\Chat\Migration\Api::registerRoutesOnInit();

        /* Community templates: the snapshot the WPOS backend asks for when a creator shares one of their sites. The same
           credential as the migration export routes (the site's MCP key, held only by the backend). See Templates\Api. */
        \WPOS\Templates\Api::registerRoutesOnInit();

        /* "What's new" announcements: which ones this user has seen or closed,
           kept in their user meta so a closed one stays closed everywhere. */
        \WPOS\Chat\AnnouncementsApi::registerRoutesOnInit();

        // Initialize dedicated Chat Page — skipped while the chat surface is
        // suppressed (handoff mode without the show_chat opt-in).
        if (!\WPOS\Chat\Security::isChatSuppressed()) {
            ReactChatPage::init();
        }
    }

    /**
     * Initialize the Visual Editor
     */
    public function initVisualEditor(): void {
        $visualEditor = $this->get(VisualEditorController::class);
        $visualEditor->init();
    }

    /**
     * Initialize the CPT Template Loader
     */
    public function initCptTemplateLoader(): void {
        $cptTemplateLoader = $this->get(CptTemplateLoader::class);
        $cptTemplateLoader->init();
    }

    /**
     * Initialize the Page Template Registrar
     */
    public function initPageTemplateRegistrar(): void {
        $this->get(PageTemplateRegistrar::class)->init();
    }

    /**
     * Initialize the Site-wide Header/Footer
     */
    public function initSiteHeaderFooter(): void {
        $siteHeaderFooter = $this->get(SiteHeaderFooter::class);
        $siteHeaderFooter->init();
    }

    /**
     * Initialize the site 404 page (PG-036)
     */
    public function initNotFoundPage(): void {
        $this->get(NotFoundPage::class)->init();
    }

    /**
     * Initialize the WooCommerce template override loader.
     * Registers wc_get_template / wc_get_template_part filters when WC
     * is active; no-op otherwise.
     */
    public function initWcTemplateLoader(): void {
        $loader = $this->get(WcTemplateLoader::class);
        $loader->register();
    }

    /**
     * Initialize the Snippet Executor
     */
    public function initSnippetExecutor(): void {
        // The free edition has no PHP runtime: SnippetRuntime runs JS/CSS snippets only.
        $snippetExecutor = Edition::allows('php_exec')
            ? $this->get(SnippetExecutor::class)
            : new \WPOS\Snippet\SnippetRuntime($this->get(SnippetRepository::class), $this->get(SnippetRunRepository::class));
        $snippetExecutor->init();
    }

    /**
     * Initialize Cache Invalidation system
     */
    public function initCacheInvalidation(): void {
        // Initialize cache invalidation hooks
        $this->get(CacheInvalidation::class);

        // Host page caches and CDNs: site-wide changes (header/footer, templates,
        // global styles and CSS, menus, theme) purge every page (PG-059).
        \WPOS\Cache\PageCachePurge::registerHooks();
    }

    /**
     * Initialize Plugin Update Checker
     */
    public function initUpdateChecker(): void {
        $this->get(UpdateChecker::class)->init();
    }

    /**
     * Initialize Theme Provider (Design System CSS injection)
     */
    public function initThemeProvider(): void {
        // Initialize theme provider hooks for CSS injection
        $this->get(ThemeProvider::class)->register();
    }

    /**
     * Initialize SEO Engine services
     */
    public function initSeoEngine(): void
    {
        $seoProvider = new \WPOS\Seo\SeoEngineProvider();

        // Freeze the incumbent while WPOS SEO is engaged (shadow/wpos_seo): gate
        // the engine's write-through OFF so migration imports never clobber the
        // incumbent's own storage, and it stays an unmodified, clean rollback
        // point. No-op on standalone sites (Null adapter never writes).
        add_filter('wpos_seo_suppress_adapter_writethrough', static function () use ($seoProvider) {
            // With an incumbent we yield the head AND keep its storage current: the
            // write-through is what routes agent edits into Yoast/Rank Math/AIOSEO.
            return $seoProvider->isEnabled() && \WPOS\Seo\Incumbent::detect() === null;
        });

        // With an incumbent we yield the head, so copy what WPOS stored for each post
        // into the incumbent (only where it holds nothing) or those values vanish.
        \WPOS\Seo\IncumbentBackfill::register();

        // Keep the stored SEO facts fresh via one background refresh per save, so the
        // public front end never has to render a post to build its JSON-LD.
        \WPOS\Seo\RenderedContent::register();

        // Phase 3 head-rendering swap: ONLY in the 'wpos_seo' state does the
        // engine render the <head> (legacy SeoFrontend not registered → one tag
        // set). In 'shadow' the engine dual-writes but LEGACY still renders, so
        // parity can be proven live with zero customer impact. Reversible.
        // PG-020: bracket the head output as the "seo" Server-Timing phase
        // (engine emits at wp_head 0, legacy at 1-3; a no-op unless armed).
        if ($seoProvider->rendersHead()) {
            \WPOS\Diagnostics\ServerTiming::bracket('wp_head', [0], 'seo', static function (): void {
                (new \WPOS\Seo\SeoEngineFrontend())->register();
            });
        } else {
            \WPOS\Diagnostics\ServerTiming::bracket('wp_head', [1, 2, 3], 'seo', function (): void {
                $this->get(SeoFrontend::class)->register();
            });
        }

        // Peripherals stay on the legacy path until Phase 2.5 ports them.
        $this->get(MetaBoxRenderer::class)->register();
        $this->get(SitemapProvider::class)->register();
        $this->get(RobotsManager::class)->register();
        $this->get(LlmsTxtGenerator::class)->register();
        // Static-file trap detection; it checks the generation switch and multisite ownership itself.
        (new \WPOS\Seo\Llms\LlmsTxtHealth($this->get(LlmsTxtGenerator::class)))->register();
    }

    /**
     * `wp wpos-atomic status|recompile` — see Widget\Atomic\AtomicCommand.
     * WP-CLI runtime only.
     */
    private function registerAtomicCommand(): void {
        if (!defined('WP_CLI') || !\WP_CLI || !class_exists('\WP_CLI')) {
            return;
        }

        // The same widgets registration compiles: active database widgets and
        // programmatic ones.
        \WP_CLI::add_command('wpos-atomic', new \WPOS\Widget\Atomic\AtomicCommand(
            fn() => $this->get(WidgetRegistry::class)->atomicDefinitions()
        ));
    }

    /**
     * Register widgets with Elementor
     */
    public function registerWidgets($widgets_manager): void {
        $registry = $this->get(WidgetRegistry::class);
        $registry->registerAll($widgets_manager);
    }

    /**
     * Register the element half of any compound-compiled widget.
     */
    public function registerCompoundElements($elements_manager): void {
        $registry = $this->get(WidgetRegistry::class);
        $registry->registerCompoundElements($elements_manager);
    }

    /**
     * Register widget category
     */
    public function registerCategories($elements_manager): void {
        $elements_manager->add_category(
            'wpos',
            [
                'title' => esc_html__('WPOS', 'ai-agent-for-wpos'),
                'icon' => 'eicon-code',
            ]
        );
    }

    /**
     * Register admin menu
     */
    public function registerAdminMenu(): void {
        $admin_menu = $this->get(AdminMenu::class);
        $admin_menu->register();
    }

    /**
     * Enqueue admin assets
     */
    public function enqueueAdminAssets(string $hook): void {
        // SEO page gets its own assets
        if (strpos($hook, 'wpos-seo') !== false) {
            wp_enqueue_style('wpos-seo',
                WPOS_URL . 'assets/admin/css/seo.css',
                [], WPOS_VERSION);
            wp_enqueue_script('wpos-seo',
                WPOS_URL . 'assets/admin/js/seo.js',
                ['jquery'], WPOS_VERSION, true);
            wp_localize_script('wpos-seo', 'wposSeo', [
                'restUrl' => untrailingslashit(rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2)),
                'nonce'   => wp_create_nonce('wp_rest'),
            ]);
            return;
        }

        // Optimization page gets its own assets (separate from main admin)
        if (strpos($hook, 'wpos-optimization') !== false) {
            wp_enqueue_style('wpos-optimization',
                WPOS_URL . 'assets/admin/css/optimization.css',
                [], WPOS_VERSION);
            wp_enqueue_script('wpos-optimization',
                WPOS_URL . 'assets/admin/js/optimization.js',
                ['jquery'], WPOS_VERSION, true);
            wp_localize_script('wpos-optimization', 'wposOptimization', [
                'restUrl' => untrailingslashit(rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2)),
                'nonce'   => wp_create_nonce('wp_rest'),
                'homeUrl' => home_url(),
            ]);
            return;
        }

        // Only load on our admin pages
        if (strpos($hook, 'wpos') === false) {
            return;
        }

        wp_enqueue_style(
            'wpos-ewb-admin',
            WPOS_URL . 'assets/admin/css/editor.css',
            [],
            WPOS_VERSION
        );

        wp_enqueue_script(
            'wpos-ewb-admin',
            WPOS_URL . 'assets/admin/js/editor.js',
            ['jquery', 'wp-util'],
            WPOS_VERSION,
            true
        );

        // Visual Canvas for admin visual editing mode
        wp_enqueue_script(
            'wpos-ewb-visual-canvas',
            WPOS_URL . 'assets/admin/js/visual-canvas.js',
            ['jquery', 'wpos-ewb-admin'],
            WPOS_VERSION,
            true
        );

        // Admin Visual Editor (iframe-based visual editing)
        wp_enqueue_script(
            'wpos-ewb-admin-visual-editor',
            WPOS_URL . 'assets/admin/js/admin-visual-editor.js',
            ['jquery', 'wpos-ewb-admin'],
            WPOS_VERSION,
            true
        );

        // Localize for admin visual editor
        wp_localize_script('wpos-ewb-admin-visual-editor', 'ewbAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpos_nonce'),
        ]);

        // Get all public post types for the data source selector
        $post_types = get_post_types(['public' => true], 'objects');
        $post_type_options = [];
        foreach ($post_types as $post_type) {
            $post_type_options[$post_type->name] = $post_type->labels->name;
        }

        // Monaco Editor base path (local)
        $monaco_base = WPOS_URL . 'assets/monaco-editor-0.55.1/package/min';

        wp_localize_script('wpos-ewb-admin', 'wposEwb', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpos_nonce'),
            'postTypes' => $post_type_options,
            'monacoBase' => $monaco_base,
            // Worker files actually shipped: the free package drops the language
            // workers (build-plugin.sh), so editor.js must not request them.
            'monacoWorkers' => array_map('basename', glob(WPOS_PATH . 'assets/monaco-editor-0.55.1/package/min/vs/assets/*.worker-*.js') ?: []),
            'visualEditorCss' => WPOS_URL . 'assets/visual-editor/css/visual-editor.css',
            'strings' => [
                'saveSuccess' => esc_html__('Widget saved successfully!', 'ai-agent-for-wpos'),
                'saveError' => esc_html__('Error saving widget.', 'ai-agent-for-wpos'),
                'deleteConfirm' => esc_html__('Are you sure you want to delete this widget?', 'ai-agent-for-wpos'),
            ],
        ]);

        // Monaco Editor CSS (local)
        wp_enqueue_style(
            'monaco-editor',
            $monaco_base . '/vs/editor/editor.main.css',
            [],
            '0.55.1'
        );

        // Monaco Editor loader (local) - loaded via inline script to avoid AMD conflicts
        // We don't enqueue loader.js directly because it conflicts with WordPress AMD scripts
        // Instead, we'll load it dynamically in the editor.js after saving/restoring global define

        // Snippet editor assets (only on snippet pages)
        if (strpos($hook, 'snippet') !== false) {
            wp_enqueue_style(
                'wpos-ewb-snippet-editor',
                WPOS_URL . 'assets/admin/css/snippet-editor.css',
                ['wpos-ewb-admin', 'monaco-editor'],
                WPOS_VERSION
            );

            wp_enqueue_script(
                'wpos-ewb-snippet-editor',
                WPOS_URL . 'assets/admin/js/snippet-editor.js',
                ['jquery', 'wpos-ewb-admin'],
                WPOS_VERSION,
                true
            );
        }

        // File editor assets (only on the file editor page)
        if (strpos($hook, 'wpos-file-editor') !== false && Edition::allows('file_editor')) {
            wp_enqueue_style(
                'wpos-ewb-file-editor',
                WPOS_URL . 'assets/admin/css/file-editor.css',
                ['wpos-ewb-admin', 'monaco-editor'],
                WPOS_VERSION
            );

            wp_enqueue_script(
                'wpos-ewb-file-editor',
                WPOS_URL . 'assets/admin/js/file-editor.js',
                ['jquery', 'wpos-ewb-admin'],
                WPOS_VERSION,
                true
            );
        }
    }

    /**
     * Enqueue frontend styles
     */
    public function enqueueFrontendStyles(): void {
        wp_enqueue_style(
            'wpos-frontend',
            WPOS_URL . 'assets/frontend/css/base.css',
            [],
            WPOS_VERSION
        );

        // Enqueue UI libraries for widgets
        $this->enqueueWidgetUILibraries();
    }

    /**
     * Enqueue UI libraries for widget development
     * Includes: Tailwind utilities (compiled), Heroicons (inline SVG)
     */
    public function enqueueWidgetUILibraries(): void {
        /* Tailwind utilities, COMPILED — not https://cdn.tailwindcss.com.
         *
         * That CDN is not a stylesheet. It is the Tailwind compiler: ~400KB of
         * JavaScript that reads the DOM and generates CSS in the browser, on
         * every page load, on every customer site. Tailwind prints the verdict
         * itself, in the console of every one of those sites: "cdn.tailwindcss
         * .com should not be used in production." It also put a third-party
         * host on the critical path of pages that have nothing to do with us.
         *
         * It could not just be dropped. The live agent prompt tells the model
         * these classes are already on the page and to use them (backend
         * prompts/general/v16.md, "UI LIBRARIES (PRE-LOADED)"), so any widget
         * the AI has written may depend on them. So the promise is kept and
         * only the delivery changes: the same layout, typography, effects,
         * responsive and animation utilities, built ahead of time by
         * `npm run build:widget-css` and served from here. 37KB gzipped and
         * cached, against 400KB that recompiles on every load.
         *
         * Colours are deliberately absent — the same prompt forbids them
         * because widget colour must come from the theme's CSS variables. See
         * chat-react/tailwind.widgets.config.js for the full reasoning.
         */
        /* On a public page this tag is printed only if the page uses one of
         * its classes (PG-016, see ConditionalWidgetAssets); `.container` is in
         * the always-printed layout sheet it depends on. */
        $this->registerWidgetLayoutStyle();
        wp_enqueue_style(
            ConditionalWidgetAssets::UTILITIES_HANDLE,
            WPOS_URL . 'assets/frontend/css/widget-utilities.css',
            [ConditionalWidgetAssets::LAYOUT_HANDLE],
            WPOS_VERSION
        );

        // Heroicons - use inline SVG in templates, no separate file needed
    }

    /**
     * Register the shared layout-container stylesheet (PG-016/017).
     *
     * `.container` and `.wf-container` used to exist only in the utility
     * sheet and the Wireframe Kit, which now print only on pages that use
     * them. This small sheet is a dependency of both, so it is printed
     * wherever either is enqueued, used on the page or not.
     */
    public function registerWidgetLayoutStyle(): void {
        wp_register_style(
            ConditionalWidgetAssets::LAYOUT_HANDLE,
            WPOS_URL . 'assets/frontend/css/widget-layout.css',
            [],
            WPOS_VERSION
        );
    }

    /**
     * Enqueue widget UI libraries on the front end (non-Elementor pages).
     * Enqueued everywhere; on public pages ConditionalWidgetAssets prints the
     * utility sheet only where its classes are used (PG-016).
     */
    public function maybeEnqueueWidgetLibraries(): void {
        // Skip if Elementor handles it
        if (did_action('elementor/frontend/after_enqueue_styles')) {
            return;
        }

        // Load UI libraries
        $this->enqueueWidgetUILibraries();
    }

    /**
     * Enqueue the Wireframe Kit stylesheet.
     *
     * A namespaced low-fidelity CSS framework (every class scoped under the
     * `.wf` root) used by AI-generated wireframe widgets for quick lo-fi
     * prototypes. Loaded on the front end and inside every builder editor so
     * a wireframe renders identically wherever it is previewed. On public
     * pages ConditionalWidgetAssets prints it only where wireframe markup is
     * used (PG-017); editors and previews always get it.
     */
    public function enqueueWireframeKit(): void {
        $this->registerWidgetLayoutStyle();
        wp_enqueue_style(
            ConditionalWidgetAssets::WIREFRAME_HANDLE,
            WPOS_URL . 'assets/wireframe/wireframe.css',
            [ConditionalWidgetAssets::LAYOUT_HANDLE],
            WPOS_VERSION
        );
    }

    /**
     * Enqueue the Divi 4 Visual Builder JS bundle when applicable.
     *
     * Two gates: (a) Divi's VB is the active editor on this request,
     * (b) the user can edit_posts (the REST endpoint we call requires
     * the same cap). We also need at least one active EWB widget — an
     * empty slug list is a no-op JS bundle.
     */
    public function enqueueDiviVbBundle(): void {
        // Only enqueue when Divi VB is loading. Divi's helper is the
        // canonical signal; fall back to a query-string check for older
        // Divi versions.
        $isVb = ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() )
            || ( isset( $_GET['et_fb'] ) && $_GET['et_fb'] === '1' );
        if ( ! $isVb ) {
            return;
        }
        if ( ! current_user_can( 'edit_posts' ) ) {
            return;
        }

        // Collect active EWB widget slugs. Same shape DiviModuleRegistry
        // mints — we ask the WposDiviModule helper rather than re-
        // implement the safe-name dance here.
        if ( ! class_exists( '\\WPOS\\BuilderBridge\\Divi\\WposDiviModule' ) ) {
            return;
        }
        $slugs = [];
        try {
            $repo    = $this->get( \WPOS\Database\WidgetRepository::class );
            $widgets = $repo->getAll();
            foreach ( $widgets as $definition ) {
                if ( ! $definition->isActive() ) {
                    continue;
                }
                $name = $definition->getName();
                if ( empty( $name ) ) {
                    continue;
                }
                $safe = \WPOS\BuilderBridge\Divi\WposDiviModule::widgetNameToSafeName( $name );
                if ( $safe === '' ) {
                    continue;
                }
                $slugs[] = 'et_pb_wpc_' . $safe;
            }
        } catch ( \Throwable $e ) {
            return;
        }
        if ( empty( $slugs ) ) {
            return;
        }
        $slugs = array_values( array_unique( $slugs ) );

        $handle = 'wpos-bb-divi4-vb';
        $src    = WPOS_URL . 'assets/builder-bridge/divi4-vb-modules.js';

        wp_register_script(
            $handle,
            $src,
            [ 'jquery' ], // jQuery is the only hard dep — React lives on window via Divi's bundle
            WPOS_VERSION,
            true
        );
        wp_localize_script( $handle, 'wposBuilderBridge', [
            'slugs'   => $slugs,
            'restUrl' => esc_url_raw( rest_url( \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1 . '/divi-render-module' ) ),
            'nonce'   => wp_create_nonce( 'wp_rest' ),
        ] );
        wp_enqueue_script( $handle );
    }

    /**
     * Inject preview bridge script on frontend pages with ?wpos_preview_bridge=1
     *
     * This enables the chat preview panel to send commands to the page
     * via postMessage (scroll, click, type, highlight, etc.)
     */
    public function maybeInjectPreviewBridge(): void {
        // Issue #58: only for a signed-in editor; never for
        // an arbitrary visitor who appends ?wpos_preview_bridge=1.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $query = [
            PreviewBridgeGuard::QUERY_FLAG => isset($_GET[PreviewBridgeGuard::QUERY_FLAG]) ? (string) $_GET[PreviewBridgeGuard::QUERY_FLAG] : '',
        ];
        // phpcs:enable
        if (!PreviewBridgeGuard::shouldActivate($query, is_admin(), current_user_can('edit_posts'))) {
            return;
        }

        wp_enqueue_script(
            'wpos-preview-bridge',
            WPOS_URL . 'assets/js/preview-bridge.js',
            [],
            WPOS_VERSION,
            true // Load in footer
        );
        // Origin allow-list + per-page handshake token, read by the bridge.
        wp_add_inline_script(
            'wpos-preview-bridge',
            'window.__WPOS_PREVIEW_BRIDGE=' . wp_json_encode(PreviewBridgeGuard::scriptConfig(), JSON_HEX_TAG | JSON_HEX_AMP) . ';',
            'before'
        );
    }

    /**
     * frame-ancestors for the preview bridge (issue #58). Sent only when the
     * bridge is active for this request (editor + ?wpos_preview_bridge=1), or on
     * non-embed responses when the opt-in wpos_preview_frame_sitewide
     * setting is on. Skips oEmbed and any response that already has a framing rule.
     *
     * @param array<string,string> $headers
     * @param mixed                $wp      WP object passed by the wp_headers filter
     * @return array<string,string>
     */
    public function addFrameAncestorsHeader($headers, $wp = null)
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $get = [
            PreviewBridgeGuard::QUERY_FLAG => isset($_GET[PreviewBridgeGuard::QUERY_FLAG]) ? (string) $_GET[PreviewBridgeGuard::QUERY_FLAG] : '',
            'embed' => isset($_GET['embed']) ? (string) $_GET['embed'] : '',
        ];
        // phpcs:enable
        $queryVars = (is_object($wp) && isset($wp->query_vars) && is_array($wp->query_vars)) ? $wp->query_vars : [];
        $active = PreviewBridgeGuard::shouldActivate($get, is_admin(), current_user_can('edit_posts'));
        return PreviewBridgeGuard::filterHeaders(
            $headers,
            function_exists('headers_list') ? headers_list() : [],
            is_admin(),
            $active,
            PreviewBridgeGuard::isEmbedRequest($queryVars, $get)
        );
    }

    /**
     * Check and run migrations
     */
    public function checkMigrations(): void {
        // Run schema migrations (create tables)
        Migrator::run();

        // Repair the snippet audit schema if it is missing. Migrator::run()
        // used to bump the stored version even when a migration failed (it now
        // retries), and this repairs the one table whose absence disables a
        // feature outright without waiting for that retry.
        // Costs one SHOW TABLES on a hook that already runs dbDelta below.
        Migrator::ensureSnippetAuditSchema();

        // Create the WPOS SEO engine tables (wp_wpos_seo_*) on UPDATE too — the
        // activate() hook only fires on install/activation, not on a plugin
        // update, so an updated site would otherwise lack the journal tables and
        // the migration would fail ("wp_wpos_seo_facts doesn't exist"). Idempotent
        // (dbDelta), same pattern as Migrator::run() above.
        (new \WPOS\Seo\SeoEngineProvider())->migrate();

        // Run data migrations (indexes, etc.). They use the wpos* names, so
        // like Migrator::run() they wait until the stored-name move is done.
        if (!RenameMigration::isComplete()) {
            return;
        }
        $migrationManager = new MigrationManager();
        try {
            $applied = $migrationManager->migrate();
            if (!empty($applied)) {
                \WPOS\Support\Log::debug('WPOS: applied migrations: ' . implode(', ', $applied));
            }
        } catch (\Exception $e) {
            \error_log('WPOS: migration error: ' . $e->getMessage());
        }
    }

    /**
     * Fire custom hook for developers to register widgets programmatically
     */
    public function fireWidgetRegistrationHook(): void {
        $registry = $this->get(WidgetRegistry::class);

        /**
         * Action hook for registering custom widgets programmatically
         *
         * @param WidgetRegistry $registry The widget registry instance
         */
        do_action('wpos/widgets/register', $registry);
    }

    /**
     * Initialize Gutenberg block support
     */
    public function initGutenberg(): void {
        $gutenbergRegistry = $this->get(GutenbergRegistry::class);
        $gutenbergRegistry->register();
    }

    /**
     * Initialize theme.json bridge for design tokens in the block editor
     */
    public function initThemeJsonProvider(): void {
        $this->get(ThemeJsonProvider::class)->register();
    }

    /**
     * Initialize block patterns for EWB widgets
     */
    public function initPatternRegistry(): void {
        $this->get(PatternRegistry::class)->register();
    }

    /**
     * Initialize FSE template parts for header/footer
     */
    public function initTemplatePartProvider(): void {
        $this->get(TemplatePartProvider::class)->register();
    }

    /**
     * Register Gutenberg block category for EWB widgets
     *
     * @param array $categories Existing block categories
     * @param \WP_Block_Editor_Context $context Block editor context
     * @return array Updated categories
     */
    public function registerGutenbergBlockCategory(array $categories, $context): array {
        $gutenbergRegistry = $this->get(GutenbergRegistry::class);
        return $gutenbergRegistry->registerBlockCategory($categories);
    }

    /**
     * Enqueue Gutenberg editor assets
     */
    public function enqueueGutenbergAssets(): void {
        $gutenbergRegistry = $this->get(GutenbergRegistry::class);
        $gutenbergRegistry->enqueueEditorAssets();
    }

    /**
     * Schedule the revision cleanup cron job
     */
    public function scheduleRevisionCleanup(): void {
        if (!wp_next_scheduled('wpos_daily_cleanup')) {
            wp_schedule_event(time(), 'daily', 'wpos_daily_cleanup');
        }
    }

    /**
     * Cleanup old revisions (older than 30 days)
     */
    public function cleanupOldRevisions(): void {
        $revisionRepo = new \WPOS\Database\RevisionRepository();
        $deleted = $revisionRepo->cleanup(30);

        // Log cleanup action
        if ($deleted > 0) {
            \WPOS\Support\Log::debug("WPOS: cleaned up {$deleted} old widget revisions");
        }
    }

    /**
     * Prune the snippet execution audit log to its retention policy, and close
     * out any run whose request died before it could record an outcome.
     */
    public function pruneSnippetRuns(): void {
        $runs = $this->get(SnippetRunRepository::class);

        $abandoned = $runs->markAbandoned();
        $deleted   = $runs->prune();

        if ($deleted > 0 || $abandoned > 0) {
            \WPOS\Support\Log::debug("WPOS: pruned {$deleted} snippet run(s), marked {$abandoned} abandoned");
        }
    }
}
