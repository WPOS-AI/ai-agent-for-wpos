<?php
/**
 * The session-less editor runtime page admin-post.php?action=wpos_gb_runtime&wpos_gb_runtime=<token> (02 §5.1,
 * decision D2): the site's own block editor scripts and assets/gutenberg-engine/runtime.js, no UI.
 *
 * - wp-admin/admin-post.php defines WP_ADMIN (is_admin() is true), runs admin_init, then dispatches
 *   admin_post_nopriv_{action} without a session and admin_post_{action} with one (the chat SPA iframe carries
 *   the administrator's cookie): both hooks run serve().
 * - serve() answers 403 with an empty body unless the gb-runtime token verifies
 *   (Security\PreviewToken::runtimeClaims(): issuer, scope, signature, life ≤ RUNTIME_MAX_TTL, jti record bound
 *   to doc and base_hash) and is spent by this load (consumeRuntime(): single use). A HEAD answers the headers
 *   without spending it. The token is not an autologin and grants nothing but this page.
 * - Then, before anything is enqueued, wp_set_current_user( 0 ): the page runs as no user whatever cookie came
 *   with it, so no capability check in plugin enqueue code passes because of the visitor and any REST nonce a
 *   script prints is user 0's (apiFetch calls made by third-party editor scripts fail closed).
 * - It fakes the post editor screen (set_current_screen( 'post' ) and WP_Screen::is_block_editor( true ), the
 *   globals of wp-admin/post-new.php) and does for assets what wp-admin/edit-form-blocks.php does (7.1.5):
 *   wp.blocks.setCategories( get_block_categories() ), unstable__bootstrapServerSideBlockDefinitions(
 *   get_block_editor_server_block_settings() ), the block bindings sources, enqueue_block_editor_assets (core
 *   hooks wp_enqueue_registered_block_scripts_and_styles there, which enqueues every block type's
 *   editor_script_handles because the screen is a block editor, wp-includes/script-loader.php:2773-2820, and
 *   wp-format-library, :2926), plus enqueue_block_assets and the core handles wp-blocks, wp-block-library,
 *   wp-block-editor, wp-format-library and every registered block's editor_script_handles and script_handles
 *   directly. The block editor settings for a post context with no post (get_block_editor_settings(),
 *   wp-includes/block-editor.php:490) go to window.wposGbRuntimeSettings. Not done: preloading REST data
 *   (block_editor_rest_api_preload, nothing is loaded for a user), post locks, meta boxes, wp.editPost
 *   (runtime.js registers core blocks the way initializeEditor does) and admin_enqueue_scripts (filter
 *   wpos_gb_runtime_admin_enqueue, default false: that hook is the whole admin's, not the editor's).
 * - It loads no post, option or user for the content it is given and saves nothing; runtime.js makes no request.
 *   Headers: X-Robots-Tag noindex, Cache-Control no-store, Content-Security-Policy frame-ancestors 'self',
 *   Referrer-Policy no-referrer, X-Content-Type-Options nosniff.
 *
 * Owner: GB-RUNTIME. Spec: 02 §5.1.
 *
 * @package WPOS\GutenbergEngine\Validate
 */

namespace WPOS\GutenbergEngine\Validate;

defined('ABSPATH') || exit;

use WPOS\Security\PreviewToken;

final class RuntimeScreen
{
    /** The script handle of assets/gutenberg-engine/runtime.js. */
    public const HANDLE = 'wpos-gb-runtime';

    /** The core packages the page enqueues itself (02 §5.1). */
    public const CORE_HANDLES = ['wp-blocks', 'wp-block-library', 'wp-block-editor', 'wp-format-library'];

    /** runtime.js dependencies. */
    public const DEPS = ['wp-blocks', 'wp-block-library', 'wp-block-editor', 'wp-data', 'wp-dom-ready', 'wp-block-serialization-default-parser'];

    /** The headers of every answer, valid token or not. */
    public const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Cache-Control'           => 'no-store, no-cache, must-revalidate, max-age=0, private',
        'Content-Security-Policy' => "frame-ancestors 'self'",
        'Referrer-Policy'         => 'no-referrer',
        'X-Content-Type-Options'  => 'nosniff',
    ];

    /** @var \Closure():void */
    private \Closure $terminate;

    /** @var \Closure(string,string):void */
    private \Closure $header;

    /** @var \Closure(int):void */
    private \Closure $status;

    /**
     * @param (callable():void)|null $terminate ends the request after the answer (default exit)
     * @param (callable(string,string):void)|null $header sends one header
     * @param (callable(int):void)|null $status sends the status
     */
    public function __construct(?callable $terminate = null, ?callable $header = null, ?callable $status = null)
    {
        $this->terminate = $terminate !== null ? \Closure::fromCallable($terminate) : static function (): void {
            exit;
        };
        $this->header = $header !== null ? \Closure::fromCallable($header) : static function (string $name, string $value): void {
            if (!headers_sent()) {
                header($name . ': ' . $value, true);
            }
        };
        $this->status = $status !== null ? \Closure::fromCallable($status) : static function (int $code): void {
            if (!headers_sent()) {
                status_header($code);
            }
        };
    }

    /**
     * Hook admin_post_wpos_gb_runtime and admin_post_nopriv_wpos_gb_runtime.
     */
    public function register(): void
    {
        add_action('admin_post_nopriv_' . EditorBridge::ACTION, [$this, 'serve']);
        add_action('admin_post_' . EditorBridge::ACTION, [$this, 'serve']);
        RuntimeHost::register();
    }

    /**
     * Serve the runtime page for a valid gb-runtime token.
     */
    public function serve(): void
    {
        foreach (self::HEADERS as $name => $value) {
            ($this->header)($name, $value);
        }
        $raw = $_GET[EditorBridge::PARAM] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- authorised by a signed single-use runtime token, unslashed and verified on the next lines.
        $token = is_string($raw) && $raw !== '' ? (string) wp_unslash($raw) : '';
        $claims = $token !== '' && strlen($token) < 4096 ? PreviewToken::runtimeClaims($token) : null;
        if ($claims === null) {
            $this->refuse();
            return;
        }
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared to a literal only.
            ($this->status)(200);
            ($this->terminate)();
            return;
        }
        if (!PreviewToken::consumeRuntime($claims)) {
            $this->refuse();
            return;
        }
        RuntimeHost::forget(EditorBridge::tokenHash($token));

        // wp-includes/pluggable.php wp_set_current_user(): from here on the request is user 0.
        wp_set_current_user(0);
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        $this->fakeEditorScreen();
        $this->enqueue();

        ($this->status)(200);
        ($this->header)('Content-Type', 'text/html; charset=' . get_option('blog_charset', 'UTF-8'));
        echo $this->page(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by core's script printers
        ($this->terminate)();
    }

    private function refuse(): void
    {
        ($this->status)(403);
        ($this->terminate)();
    }

    /** The globals and screen of wp-admin/post-new.php for the post type "post", with is_block_editor(). */
    private function fakeEditorScreen(): void
    {
        if (!class_exists('\WP_Screen') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        }
        if (!function_exists('set_current_screen') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/screen.php';
        }
        // get_block_editor_server_block_settings() (enqueue()); admin-post.php loads it with wp-admin/includes/admin.php.
        if (!function_exists('get_block_editor_server_block_settings') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/post.php';
        }
        // phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- the editor screen is faked on purpose.
        $GLOBALS['typenow'] = 'post';
        $GLOBALS['post_type'] = 'post';
        $GLOBALS['pagenow'] = 'post-new.php';
        $GLOBALS['hook_suffix'] = 'post-new.php';
        // phpcs:enable
        // wp-admin/includes/screen.php set_current_screen(); edit-form-blocks.php:28-29.
        set_current_screen('post');
        $screen = get_current_screen();
        if ($screen instanceof \WP_Screen) {
            $screen->is_block_editor(true);
        }
    }

    /**
     * Enqueue what the post editor enqueues for blocks, and runtime.js with the block editor settings.
     */
    private function enqueue(): void
    {
        $context = new \WP_Block_Editor_Context(['name' => 'core/edit-post']);
        $json = JSON_HEX_TAG | JSON_UNESCAPED_SLASHES;

        // wp-admin/edit-form-blocks.php:146-150, 176-180, 183-198.
        wp_add_inline_script('wp-blocks', sprintf('wp.blocks.setCategories( %s );', wp_json_encode(get_block_categories($context), $json)), 'after');
        wp_add_inline_script('wp-blocks', 'wp.blocks.unstable__bootstrapServerSideBlockDefinitions(' . wp_json_encode(get_block_editor_server_block_settings(), $json) . ');');
        if (function_exists('get_all_registered_block_bindings_sources')) {
            $sources = [];
            foreach (get_all_registered_block_bindings_sources() as $source) {
                $sources[] = ['name' => $source->name, 'label' => $source->label, 'usesContext' => $source->uses_context];
            }
            if ($sources !== []) {
                wp_add_inline_script('wp-blocks', sprintf('for ( const source of %s ) { wp.blocks.registerBlockBindingsSource( source ); }', wp_json_encode($sources, $json)));
            }
        }

        foreach (self::CORE_HANDLES as $handle) {
            wp_enqueue_script($handle);
        }
        // edit-form-blocks.php:385; core and plugins enqueue block editor assets here.
        do_action('enqueue_block_editor_assets');
        do_action('enqueue_block_assets');
        if (apply_filters('wpos_gb_runtime_admin_enqueue', false)) {
            do_action('admin_enqueue_scripts', 'post-new.php');
        }
        foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $type) {
            foreach (array_merge((array) $type->editor_script_handles, (array) $type->script_handles) as $handle) {
                if (is_string($handle) && $handle !== '') {
                    wp_enqueue_script($handle);
                }
            }
        }

        $settings = get_block_editor_settings([], $context);
        $version = defined('WPOS_VERSION') ? WPOS_VERSION : false;
        $base = defined('WPOS_URL') ? WPOS_URL : plugins_url('/', dirname(__DIR__, 2));
        wp_enqueue_script(self::HANDLE, $base . 'assets/gutenberg-engine/runtime.js', self::DEPS, $version, true);
        wp_add_inline_script(self::HANDLE, 'window.wposGbRuntimeSettings = ' . wp_json_encode($settings, $json) . ';', 'before');
    }

    /** The page: the editor scripts and runtime.js, no UI. */
    private function page(): string
    {
        // wp-includes/script-loader.php script_concat_settings(): one tag per handle, no load-scripts.php.
        $GLOBALS['concatenate_scripts'] = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        ob_start();
        echo "<!DOCTYPE html>\n<html><head><meta charset=\"" . esc_attr((string) get_option('blog_charset', 'UTF-8')) . "\">\n";
        echo "<meta name=\"robots\" content=\"noindex, nofollow\">\n<title>WPOS editor runtime</title>\n";
        print_head_scripts();
        echo "</head>\n<body>\n";
        print_footer_scripts();
        if (function_exists('wp_script_modules')) {
            $modules = wp_script_modules();
            foreach (['print_import_map', 'print_enqueued_script_modules', 'print_script_module_preloads', 'print_script_module_data'] as $m) {
                if (method_exists($modules, $m)) {
                    $modules->$m();
                }
            }
        }
        echo "</body></html>\n";
        return (string) ob_get_clean();
    }
}
