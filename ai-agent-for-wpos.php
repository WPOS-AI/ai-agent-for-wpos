<?php
/**
 * Plugin Name: AI Agent for WPOS
 * Plugin URI: https://wpos.ai
 * Description: Chat with an AI agent that builds and edits pages in Elementor or the block editor, plus a local SEO engine, undo and snippets. Needs a WPOS account for AI.
 * Version: 2.7.256
 * Author: WPOS
 * Author URI: https://wpos.ai
 * Text Domain: ai-agent-for-wpos
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Elementor tested up to: 4.2.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace WPOS;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Coexistence guard. The direct package (wpcursor-ewb) and the WordPress.org
// package (ai-agent-for-wpos) are the same code base under two folder names, so
// both can be active at once. Whichever loads second must not redeclare the
// constants or classes below (a fatal "cannot redeclare" error that takes the
// whole site down). It shows a notice and stops instead. The return sits before
// every define and before the class body is reached at runtime. Init is declared
// inside a conditional block below: a top-level class is bound when the file is
// compiled, before this return runs, so a copy that stands down while loading
// FIRST would still take the name and the running copy would then fatal on its
// own Init. Same file in both editions, so the guard covers both directions.
//
// Builds from before the WPOS rename use the old namespace and constants, so
// they no longer collide at the PHP level, and they carry no guard of their
// own: both copies would run against the same data. This copy therefore also
// stands down when an active plugin file of a pre-rename build is present,
// whatever the load order.
$wpos_legacy_copy_active = (static function (): bool {
    if (defined('WPCURSOR_EWB_VERSION') || class_exists('WPCursor\\EWB\\Init', false)) {
        return true;
    }
    $active = (array) get_option('active_plugins', []);
    if (is_multisite()) {
        $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    $self = wp_normalize_path(__FILE__);
    foreach ($active as $rel) {
        $rel = (string) $rel;
        if (!preg_match('~/(wpcursor-ewb|ai-agent-for-wpos|wpos-ai-agent)\.php$~', $rel)) {
            continue;
        }
        $path = wp_normalize_path(WP_PLUGIN_DIR . '/' . $rel);
        if ($path === $self || !is_readable($path)) {
            continue;
        }
        // The WordPress.org copy always yields to the direct/full build
        // (wpcursor-ewb.php), whatever the load order: a paying customer who
        // also activates the free plugin keeps every feature.
        if (basename($self) === 'ai-agent-for-wpos.php' && basename($rel) === 'wpcursor-ewb.php') {
            return true;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the header of a local plugin file to tell builds apart.
        $head = (string) file_get_contents($path, false, null, 0, 8192);
        if (strpos($head, 'namespace WPCursor\\EWB;') !== false) {
            return true;
        }
    }
    return false;
})();
if (defined('WPOS_VERSION') || $wpos_legacy_copy_active) {
    $wpos_duplicate_copy = plugin_basename(__FILE__);
    add_action('admin_notices', static function () use ($wpos_duplicate_copy): void {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        // Name each copy the way the Plugins screen does, so the owner can
        // tell which one to deactivate.
        $name = static function (string $basename, bool $withFile = true): string {
            if ($basename === '') {
                return __('Another copy of WPOS', 'ai-agent-for-wpos');
            }
            $label = basename($basename) === 'ai-agent-for-wpos.php' ? 'AI Agent for WPOS' : 'WPOS';
            return $withFile ? $label . ' (' . $basename . ')' : $label;
        };
        $loaded = defined('WPOS_BASENAME') ? (string) WPOS_BASENAME : '';
        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: name and folder/file of the copy that is running, 2: name and folder/file of the copy that is switched off, 3: name of the copy that is switched off. */
                __('Two copies of WPOS are active. %1$s is running; %2$s is switched off and does nothing while both are active. Deactivate %3$s on the Plugins screen.', 'ai-agent-for-wpos'),
                $name($loaded),
                $name($wpos_duplicate_copy),
                $name($wpos_duplicate_copy, false)
            ))
        );
    });
    unset($wpos_duplicate_copy, $wpos_legacy_copy_active);
    return;
}
unset($wpos_legacy_copy_active);

// Constants a site owner may have set in wp-config.php under the pre-rename
// names keep working: each old name seeds its WPOS_* equivalent.
foreach ([
    'WPCURSOR_API_URL'                      => 'WPOS_API_URL',
    'WPCURSOR_WS_URL'                       => 'WPOS_WS_URL',
    'WPCURSOR_PREVIOUS_KEYS'                => 'WPOS_PREVIOUS_KEYS',
    'WPCURSOR_ENCRYPTION_V1'                => 'WPOS_ENCRYPTION_V1',
    'WPCURSOR_DOMAIN_LOCK_BYPASS'           => 'WPOS_DOMAIN_LOCK_BYPASS',
    'WPCURSOR_TRUSTED_PROXIES'              => 'WPOS_TRUSTED_PROXIES',
    'WPCURSOR_TEMPLATE_MULTI_BUILDER'       => 'WPOS_TEMPLATE_MULTI_BUILDER',
    'WPCURSOR_TEMPLATE_DIVI'                => 'WPOS_TEMPLATE_DIVI',
    'WPCURSOR_REACT_SETTINGS'               => 'WPOS_REACT_SETTINGS',
    'WPCURSOR_EWB_REMOVE_DATA_ON_UNINSTALL' => 'WPOS_REMOVE_DATA_ON_UNINSTALL',
    'WPCURSOR_EWB_DEV'                      => 'WPOS_DEV',
    'WPCURSOR_EWB_UPDATE_PUBLIC_KEY'        => 'WPOS_UPDATE_PUBLIC_KEY',
] as $wpos_old_const => $wpos_new_const) {
    if (defined($wpos_old_const) && !defined($wpos_new_const)) {
        define($wpos_new_const, constant($wpos_old_const));
    }
}
unset($wpos_old_const, $wpos_new_const);

// Plugin constants
define('WPOS_VERSION', '2.7.256');
if (!defined('WPOS_FILE')) {
    define('WPOS_FILE', __FILE__);
}
if (!defined('WPOS_PATH')) {
    define('WPOS_PATH', plugin_dir_path(__FILE__));
}
if (!defined('WPOS_URL')) {
    define('WPOS_URL', plugin_dir_url(__FILE__));
}
if (!defined('WPOS_BASENAME')) {
    define('WPOS_BASENAME', plugin_basename(__FILE__));
}

// Build provenance. build-plugin.sh writes build-info.php into the package, so
// a deployed site can be traced back to the exact commit it was built from —
// the version number alone cannot do that, since several builds of the same
// version exist during a release cycle. A plain git checkout has no such file
// and reports 'source'.
if (file_exists(__DIR__ . '/build-info.php')) {
    require_once __DIR__ . '/build-info.php';
}
if (!defined('WPOS_BUILD_SHA')) {
    define('WPOS_BUILD_SHA', 'source');
}
if (!defined('WPOS_BUILD_TIME')) {
    define('WPOS_BUILD_TIME', '');
}
if (!defined('WPOS_BUILD_REF')) {
    define('WPOS_BUILD_REF', '');
}
if (!defined('WPOS_BUILD_ENV')) {
    define('WPOS_BUILD_ENV', 'source');
}

// React Settings sunset feature flag (Phase 10.1).
// When true, /wp-admin Settings menu redirects to the React Settings panel.
// Set to false in wp-config.php to roll back to the legacy tabbed page:
//   define('WPOS_REACT_SETTINGS', false);
if (!defined('WPOS_REACT_SETTINGS')) {
    define('WPOS_REACT_SETTINGS', true);
}

// WPOS API constants (for Chat/Licensing).
//
// These are the LAST word, not the first. build-info.php above has already
// defined the pair for a packaged build, stamped with the backend that package
// was downloaded from: production for app.wpos.ai, the dev API for the
// dev app. A ZIP served as a plain file download cannot work that
// out at runtime, so it is decided at build time instead. The guards below
// therefore only fire when there is no stamp to defer to, which means a plain
// git checkout or a site whose wp-config.php sets its own. Production is the
// right answer for both.
//
// Whatever lands here is still only a default. Settings::getApiUrl() prefers
// the wpos_api_url option, which is what a dev or staging site is actually
// pointed at, and every backend call in the plugin goes through that accessor.
require_once __DIR__ . '/src/Core/LegacyProtocol.php';
if (!defined('WPOS_API_URL')) {
    define('WPOS_API_URL', Core\LegacyProtocol::API_HOST);
}

if (!defined('WPOS_WS_URL')) {
    define('WPOS_WS_URL', Core\LegacyProtocol::WS_HOST);
}

// Conditional on purpose, so PHP declares Init only when this line runs (see the
// coexistence guard at the top). Not indented, to keep the class body's history.
if (!class_exists(__NAMESPACE__ . '\\Init', false)) {

/**
 * Initialize the plugin
 */
final class Init {

    private static ?Init $instance = null;

    /**
     * Minimum Elementor Version
     */
    const MINIMUM_ELEMENTOR_VERSION = '3.0.0';

    /**
     * Minimum PHP Version
     */
    const MINIMUM_PHP_VERSION = '7.4';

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
     * Private constructor
     */
    private function __construct() {
        $this->checkRequirements();
    }

    /**
     * Check plugin requirements
     */
    private function checkRequirements(): void {
        // Check PHP version
        if (version_compare(PHP_VERSION, self::MINIMUM_PHP_VERSION, '<')) {
            add_action('admin_notices', [$this, 'adminNoticePHPVersion']);
            return;
        }

        // Check Elementor version if it's active (no notice if not installed)
        if (did_action('elementor/loaded')) {
            if (!version_compare(ELEMENTOR_VERSION, self::MINIMUM_ELEMENTOR_VERSION, '>=')) {
                add_action('admin_notices', [$this, 'adminNoticeElementorVersion']);
            }
        }

        // Plugin works with Gutenberg (WordPress 5.0+) or Elementor - initialize regardless
        $this->init();
    }

    /**
     * Initialize plugin components
     */
    private function init(): void {
        $bootStart = microtime(true);

        // Load Composer autoloader
        $autoloader = WPOS_PATH . 'vendor/autoload.php';
        if (file_exists($autoloader)) {
            require_once $autoloader;
        }

        // Load our autoloader for src/ classes
        spl_autoload_register([$this, 'autoload']);

        // Move stored data from the pre-rename wpcursor* names to wpos* names,
        // once, before anything reads an option (Core\Plugin is built at 20).
        add_action('plugins_loaded', [Core\RenameMigration::class, 'maybeRun'], 0);

        // Third-party code hooked to the pre-rename wpcursor_* filters and
        // actions keeps working (fired as deprecated hooks).
        Core\LegacyHooks::register();

        // Show health check issues as admin notices
        add_action('admin_notices', [$this, 'showHealthCheckNotices']);

        // Register AJAX handler for clearing errors
        add_action('wp_ajax_wpos_clear_errors', [$this, 'ajaxClearErrors']);

        // Initialize the main plugin class
        add_action('plugins_loaded', function() {
            // Another request is still moving the stored names: booting on
            // half-moved data would write defaults under the new names.
            if (Core\RenameMigration::isDeferred()) {
                return;
            }
            Diagnostics\ServerTiming::measure('boot', static fn() => Core\Plugin::instance());
        }, 20);

        // Deferred rewrite-rules flush (#1171). Runs at wp_loaded — AFTER init
        // — because core only registers the ^wp-json REST rules on init
        // (rest_api_init() in default-filters.php) and CPT/custom rules land
        // there too. The old home at plugins_loaded only worked because
        // WP_Rewrite::flush_rules() silently defers pre-wp_loaded calls; hook
        // where the flush actually has to run. Two triggers:
        //
        //  1. The activation signal set in activate(). It has NO expiry: the
        //     old 60-second TTL is why fresh installs 404'd on /wp-json/ —
        //     hosting provisioners activate plugins via WP-CLI, the first real
        //     web request comes minutes or hours later, the transient was long
        //     gone, and the flush never happened. The user then hit the
        //     Welcome screen with stale rewrite rules and license activation
        //     failed with a REST 404 until someone saved Permalinks.
        //
        //  2. A version-gated catch-all (admin requests only): one flush per
        //     plugin version, so a site already stuck with stale rules — the
        //     permalink structure was changed straight in the DB, the site was
        //     migrated, an old build hit the expired-transient path above —
        //     self-heals on its first wp-admin visit after any plugin update,
        //     with no one touching Settings → Permalinks.
        add_action('wp_loaded', function() {
            $needsFlush = false;

            if (get_transient('wpos_flush_rewrite_rules')) {
                delete_transient('wpos_flush_rewrite_rules');
                $needsFlush = true;
            }

            if (is_admin() && get_option('wpos_rewrite_flush_version') !== WPOS_VERSION) {
                update_option('wpos_rewrite_flush_version', WPOS_VERSION, false);
                $needsFlush = true;
            }

            if ($needsFlush) {
                flush_rewrite_rules();
            }
        });

        // Flush rewrite rules after REST API routes are registered
        add_action('rest_api_init', function() {
            if (get_transient('wpos_flush_rewrite_rules_rest')) {
                delete_transient('wpos_flush_rewrite_rules_rest');
                flush_rewrite_rules();
            }
        }, 999);

        // Redirect to chat page after first activation
        add_action('admin_init', [$this, 'activationRedirect']);

        // Register activation hook
        register_activation_hook(__FILE__, [$this, 'activate']);

        // Register deactivation hook
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);

        // Opcache invalidation after WP-driven updates. WP 5.5+ ships
        // wp_opcache_invalidate() which silently no-ops when opcache is
        // restricted (disable_functions, opcache.restrict_api) — safe on
        // every host. Without this, Hostinger-class hosts with
        // opcache.validate_timestamps=0 keep serving the previous version's
        // bytecode for src/**/*.php even after the plugin update replaces
        // the files on disk. Diagnosed via Hostinger customer 2026-05-20
        // where v2.1.281 DomainLock bytecode kept executing under a v2.1.292
        // plugin until manual deactivate/reactivate cleared the cache.
        add_action('upgrader_process_complete', [$this, 'invalidateOpcacheAfterUpgrade'], 10, 2);

        // PG-020: opt-in Server-Timing header. Arms only for admins (logged-in
        // cookie), a debug query/header, or an explicit WPOS_SERVER_TIMING;
        // an anonymous visitor gets no hooks and no output buffer.
        Diagnostics\ServerTiming::boot($bootStart);
    }

    /**
     * PSR-4 Autoloader for src/ directory with enhanced error handling
     */
    public function autoload(string $class): void {
        // Only handle our namespace
        $prefix = 'WPOS\\';
        $len = strlen($prefix);

        if (strncmp($prefix, $class, $len) !== 0) {
            return;
        }

        // Get relative class name
        $relative_class = substr($class, $len);

        // Convert namespace to file path
        $file = WPOS_PATH . 'src/' . str_replace('\\', '/', $relative_class) . '.php';

        // Check if file exists
        if (!file_exists($file)) {
            // File doesn't exist - this is normal for classes in vendor/ or other namespaces
            return;
        }

        // Check if file is readable before attempting to load
        if (!is_readable($file)) {
            // Store permission error for display
            $error = sprintf(
                'WPOS: Cannot read class file "%s" (permissions issue). Check file permissions.',
                str_replace(WPOS_PATH, '', $file)
            );

            // Store in transient for admin notice
            $errors = get_transient('wpos_autoload_errors') ?: [];
            $errors[] = [
                'class' => $class,
                'file' => $file,
                'time' => time(),
            ];
            set_transient('wpos_autoload_errors', $errors, HOUR_IN_SECONDS);

            // Log to error log
            error_log($error);

            // Trigger error for debugging (doesn't halt execution)
            trigger_error(esc_html($error), E_USER_WARNING);

            return;
        }

        // Load the file
        require_once $file;
    }

    /**
     * Flush opcache for every plugin PHP file after a WP-driven update so
     * the new bytecode is loaded immediately. Without this, hosts running
     * opcache.validate_timestamps=0 keep serving previous-version bytecode
     * indefinitely for unchanged file paths.
     *
     * @param \WP_Upgrader $upgrader Unused — the upgrader instance.
     * @param array $options Upgrade context (action, type, plugins).
     */
    public function invalidateOpcacheAfterUpgrade($upgrader, $options): void {
        if (!is_array($options)) return;
        if (($options['action'] ?? '') !== 'update') return;
        if (($options['type'] ?? '') !== 'plugin') return;
        $plugins = $options['plugins'] ?? [];
        if (!is_array($plugins)) return;
        $ourSlug = plugin_basename(__FILE__);
        if (!in_array($ourSlug, $plugins, true)) return;

        // wp_opcache_invalidate() is the canonical safe wrapper (WP 5.5+).
        // It checks function_exists('opcache_invalidate'), opcache.restrict_api,
        // and silently no-ops when restricted. We call it on every .php under
        // the plugin dir.
        if (!function_exists('wp_opcache_invalidate')) return;
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(WPOS_PATH, \FilesystemIterator::SKIP_DOTS));
        foreach ($iter as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                wp_opcache_invalidate($file->getPathname(), true);
            }
        }
    }

    /**
     * Plugin activation
     */
    public function activate(): void {
        // Stored names first (wpcursor* -> wpos*), so the schema below sees
        // the renamed tables and never creates empty ones beside them.
        if (class_exists('WPOS\\Core\\RenameMigration')) {
            Core\RenameMigration::maybeRun();
        }

        // Run health check to detect file permission issues
        if (class_exists('WPOS\\Core\\HealthCheck')) {
            $issues = Core\HealthCheck::run();
            if (!empty($issues)) {
                Core\HealthCheck::storeResults($issues);
                // Critical issues will be shown as admin notice after activation
            }
        }

        // Create database tables
        if (class_exists('WPOS\\Database\\Migrator')) {
            Database\Migrator::run();
        }

        // Decide read-only DB introspection support now, so a site that is
        // activated and connected without ever opening wp-admin (migration 004
        // only runs on admin_init) does not answer host_unsupported.
        if (Core\Edition::allows('introspect_sql') && class_exists('WPOS\\Introspect\\DbCapability')) {
            Introspect\DbCapability::probeAndStore();
        }

        // Create the WPOS SEO engine tables (wp_wpos_seo_*). Idempotent; runs
        // regardless of the wpos_seo_engine flag so the schema is ready
        // before the engine is switched on. See Seo\SeoEngineProvider.
        if (class_exists('WPOS\\Seo\\SeoEngineProvider')) {
            (new Seo\SeoEngineProvider())->migrate();

            // Auto-enable WPOS SEO as the DEFAULT SEO system on a genuinely fresh
            // install — no engine flag set yet, no active incumbent (Yoast/RankMath/
            // AIOSEO), and no existing ewb-seo data. Such a site renders straight
            // from the engine (the derive path is legacy-equivalent + canary-
            // verified) with nothing to migrate. Existing/incumbent sites stay
            // 'legacy' (the per-site opt-in migration path is unchanged).
            // Only with complete storage: on a host where a table could not be
            // created (e.g. a MyISAM default before the side table pinned InnoDB),
            // the site stays on legacy instead of reading from a missing table.
            if (get_option('wpos_seo_engine') === false
                && Seo\SeoEngineProvider::isFreshInstall()
                && Seo\SeoEngineProvider::missingTables() === []) {
                add_option('wpos_seo_engine', Seo\SeoEngineProvider::STATE_WPOS_SEO);
            }
        }

        // Set default chat options
        if (get_option('wpos_enabled') === false) {
            add_option('wpos_enabled', true);
        }

        // Schedule a rewrite-rules flush for the next real request (consumed at
        // wp_loaded / rest_api_init). NO expiry (#1171): activation often runs
        // via WP-CLI (hosting provisioners, installers) where the first web
        // request arrives much later — a TTL here meant the flush silently
        // never ran and /wp-json/ 404'd on the Welcome screen.
        set_transient('wpos_flush_rewrite_rules', true);
        set_transient('wpos_flush_rewrite_rules_rest', true);

        // Track plugin activation
        self::trackPluginEvent('plugin_activated');

        // Set flag to redirect to chat page after activation
        set_transient('wpos_activation_redirect', true, 30);
    }

    /**
     * Redirect to chat page after plugin activation
     */
    public function activationRedirect(): void {
        // WP-CLI fires admin_init too, and the redirect's exit ended the CLI
        // process silently (status 0): `wp plugin activate other-plugin` right
        // after activating this one printed nothing and activated nothing.
        if ((defined('WP_CLI') && WP_CLI) || wp_doing_cron()) {
            return;
        }
        if (!get_transient('wpos_activation_redirect')) {
            return;
        }

        delete_transient('wpos_activation_redirect');

        // Don't redirect on bulk activation or network admin
        if (wp_doing_ajax() || is_network_admin() || isset($_GET['activate-multi'])) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=wpos'));
        exit;
    }

    /**
     * Plugin deactivation
     */
    public function deactivate($networkWide = false): void {
        // Unschedule the plugin's cron events. They used to outlive it: WordPress
        // went on firing hooks no listener was attached to, indefinitely.
        if (class_exists(Core\Uninstaller::class)) {
            Core\Uninstaller::clearScheduledEvents((bool) $networkWide);
        }

        // Notify backend so this site is marked inactive immediately
        $licenseToken = get_option('wpos_license_token');
        if ($licenseToken) {
            wp_remote_request(
                self::apiBaseUrl() . '/api/license/sites/me',
                [
                    'method'   => 'DELETE',
                    'headers'  => [
                        'Authorization' => 'Bearer ' . $licenseToken,
                        'Content-Type'  => 'application/json',
                    ],
                    'timeout'  => 10,
                    'blocking' => false, // fire-and-forget, don't slow down deactivation
                ]
            );
        }

        // Clean up chat transients
        delete_transient('wpos_license_status');
        /* Through the clearer, because the licence answer is no longer ONE
         * transient. It became per-WordPress-user when per-member identity
         * landed, so delete_transient('wpos_license_info') names a row
         * nothing writes any more: every user's copy survived deactivation, and
         * reactivating served a plan, balance and role from before the site was
         * disconnected.
         *
         * Nine other callers moved to the clearer and this one was missed — the
         * only clear that lives outside src/, which is why a search over the
         * class files found the rest and not this.
         *
         * Guarded: deactivation can run with the autoloader in an odd state,
         * and a fatal there would leave the plugin half-deactivated. */
        if (class_exists(\WPOS\Chat\Api::class)) {
            \WPOS\Chat\Api::clearLicenseInfoCache();
        }

        // Clean up SEO transients and flush-tracking options
        // (Settings like wpos_seo_settings survive deactivate/reactivate)
        delete_transient('wpos_seo_llms_txt');
        delete_transient('wpos_seo_sitemap_generated');
        delete_option('wpos_seo_llms_rewrite_flushed');

        // Flush rewrite rules
        flush_rewrite_rules();

        // Track plugin deactivation
        self::trackPluginEvent('plugin_deactivated');
    }

    /**
     * Backend base URL for the two calls this file makes directly.
     *
     * Settings::getApiUrl() is the answer everywhere else in the plugin: it
     * prefers the wpos_api_url option, which is where a dev or staging site
     * is actually pointed, and only falls back to WPOS_API_URL. Reading the
     * constant here instead sent both calls to whichever backend the package
     * was BUILT for, so a site repointed at staging still deregistered itself
     * from — and reported its analytics to — the build's backend. Deregistering
     * the wrong site is worse than not deregistering at all.
     *
     * Guarded with class_exists() rather than calling straight through, for the
     * same reason the Chat\Api call in deactivate() is: these two run inside
     * the activation and deactivation hooks, where the autoloader can be in an
     * odd state, and a fatal there would leave the plugin half-deactivated.
     * The constant is the right fallback — for a packaged build it is already
     * stamped with that package's own backend.
     *
     * Trailing slash trimmed because every caller appends '/api/...', matching
     * SettingsApi and Security, which rtrim the same accessor.
     */
    private static function apiBaseUrl(): string {
        if (class_exists(Chat\Settings::class)) {
            $url = Chat\Settings::getApiUrl();
            if ($url !== '') {
                return rtrim($url, '/');
            }
        }

        return rtrim(WPOS_API_URL, '/');
    }

    /**
     * Fire-and-forget analytics event to backend via wp-sync endpoint.
     * Uses license token for authentication. Non-blocking.
     */
    private static function trackPluginEvent(string $event, array $properties = []): void {
        // Free (WordPress.org): only after the admin opted in to analytics; an
        // untouched site defaults to off. Full: the setting defaults to on, as
        // before. Both editions also need a licence token (below).
        $analyticsEnabled = class_exists(Chat\Settings::class)
            ? Chat\Settings::analyticsEnabled()
            : (bool) get_option('wpos_analytics_enabled', false);
        if (!$analyticsEnabled) return;

        $token = get_option('wpos_license_token');
        if (!$token) return;

        wp_remote_post(
            self::apiBaseUrl() . '/api/wp-sync/track',
            [
                'method'   => 'POST',
                'headers'  => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ],
                'body'     => wp_json_encode([
                    'event'      => $event,
                    'properties' => array_merge($properties, [
                        'plugin_version' => WPOS_VERSION,
                        'wp_version'     => get_bloginfo('version'),
                        'php_version'    => PHP_VERSION,
                        'domain'         => home_url(),
                        'edition'        => class_exists(Core\Edition::class) ? Core\Edition::current() : 'full',
                    ]),
                ]),
                'timeout'  => 5,
                'blocking' => false,
            ]
        );
    }

    /**
     * Admin notice for PHP version requirement
     */
    public function adminNoticePHPVersion(): void {
        $message = sprintf(
            /* translators: 1: required PHP version, 2: running PHP version. */
            esc_html__('WPOS requires PHP version %1$s or higher. You are running version %2$s.', 'ai-agent-for-wpos'),
            self::MINIMUM_PHP_VERSION,
            PHP_VERSION
        );
        printf('<div class="notice notice-error"><p>%s</p></div>', wp_kses_post($message));
    }

    /**
     * Admin notice for Elementor info (optional feature)
     */
    public function adminNoticeElementorInfo(): void {
        $message = esc_html__('WPOS: Elementor is not detected. The plugin works with Gutenberg blocks. Install Elementor for additional widget building features.', 'ai-agent-for-wpos');
        printf('<div class="notice notice-info is-dismissible"><p>%s</p></div>', wp_kses_post($message));
    }

    /**
     * Admin notice for Elementor version requirement
     */
    public function adminNoticeElementorVersion(): void {
        $message = sprintf(
            /* translators: 1: required Elementor version, 2: installed Elementor version. */
            esc_html__('WPOS requires Elementor version %1$s or higher. You are running version %2$s.', 'ai-agent-for-wpos'),
            self::MINIMUM_ELEMENTOR_VERSION,
            ELEMENTOR_VERSION
        );
        printf('<div class="notice notice-error"><p>%s</p></div>', wp_kses_post($message));
    }

    /**
     * AJAX handler for clearing error notices
     */
    public function ajaxClearErrors(): void {
        check_ajax_referer('wpos_clear_errors');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }

        delete_transient('wpos_autoload_errors');
        delete_transient('wpos_health_issues');

        wp_send_json_success();
    }

    /**
     * Show health check issues as admin notices
     */
    public function showHealthCheckNotices(): void {
        // Server paths and shell commands are for administrators only.
        if (!current_user_can('manage_options')) {
            return;
        }

        // Show autoloader errors
        $autoloadErrors = get_transient('wpos_autoload_errors');
        if (!empty($autoloadErrors)) {
            echo '<div class="notice notice-error"><p><strong>WPOS: File Permission Errors Detected</strong></p>';
            echo '<p>The following class files could not be loaded due to permission issues:</p>';
            echo '<ul style="margin-left: 20px;">';
            foreach ($autoloadErrors as $error) {
                $relPath = str_replace(WPOS_PATH, '', $error['file']);
                printf(
                    '<li><code>%s</code> (class: <code>%s</code>)</li>',
                    esc_html($relPath),
                    esc_html($error['class'])
                );
            }
            echo '</ul>';
            echo '<p><strong>Fix:</strong> Run the following commands on your server:</p>';
            echo '<pre style="background: #f0f0f0; padding: 10px; overflow-x: auto;">';
            echo 'cd ' . esc_html(WPOS_PATH) . "\n";
            echo 'find . -type f -exec chmod 644 {} +' . "\n";
            echo 'find . -type d -exec chmod 755 {} +';
            echo '</pre>';
            echo '<p><a href="#" onclick="jQuery.post(ajaxurl, {action: \'wpos_clear_errors\', _wpnonce: \'' . esc_js(wp_create_nonce('wpos_clear_errors')) . '\'}, function() { location.reload(); }); return false;" class="button">Dismiss (after fixing)</a></p>';
            echo '</div>';
        }

        // Show health check issues
        if (!class_exists('WPOS\\Core\\HealthCheck')) {
            return;
        }

        $issues = Core\HealthCheck::getStoredResults();
        if (!empty($issues)) {
            echo wp_kses_post(Core\HealthCheck::formatAdminNotice($issues));
        }
    }
}

} // end if (!class_exists(Init))

// Initialize the plugin
Init::instance();
