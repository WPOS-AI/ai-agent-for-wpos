<?php
/**
 * WooCommerce Template Loader
 *
 * @package WPOS
 */

namespace WPOS\WooCommerce;

defined('ABSPATH') || exit;

use WPOS\Template\TwigEngine;

/**
 * Hooks into WooCommerce's runtime template resolution
 * (wc_get_template / wc_get_template_part) and substitutes a plugin-provided
 * render shim whenever an active override exists in the registry.
 *
 * The shim file (render-override.php) reads the matching frame off this
 * class's static stack and renders the stored Twig source.
 *
 * Why a stack and not just a single property: WC may compose templates
 * (e.g. archive-product.php includes content-product.php in a loop), and
 * include() is synchronous so the frames nest LIFO. Each push must be
 * paired with exactly one pop in the shim.
 */
class TemplateLoader {

    /**
     * LIFO stack of pending override frames.
     *
     * Each frame: ['name' => string, 'args' => array, 'row' => array<string,mixed>]
     *
     * @var array<int,array<string,mixed>>
     */
    private static array $stack = [];

    public function __construct(
        private TemplateOverrideRegistry $registry,
        private TwigEngine $twig
    ) {}

    /**
     * Wire the WC template filters. Safe to call when WC is not active —
     * the filters simply never fire.
     */
    public function register(): void {
        // Guard: only attach when WC is actually loaded. Cheap re-check at
        // filter time too in case something unloads WC mid-request.
        if (!self::isWooCommerceActive()) {
            return;
        }

        // Priority PHP_INT_MAX so we always run LAST. Critical: if we ran at
        // priority 10 (the default) and another plugin filtered wc_get_template
        // at >10 to replace our shim path back to a regular file, our pushed
        // frame would stay on the static stack inside this request and the
        // next override-include would pop an unrelated frame — rendering the
        // wrong template's Twig source. Running last guarantees nothing
        // rewrites our shim path after we set it.
        add_filter('wc_get_template',      [$this, 'filterGetTemplate'],      PHP_INT_MAX, 5);
        add_filter('wc_get_template_part', [$this, 'filterGetTemplatePart'],  PHP_INT_MAX, 3);

        add_action('admin_notices', [self::class, 'renderFailureNotice']);
    }

    /** Option holding the overrides that failed to render: name => [message, time]. */
    public const FAILURES_OPTION = 'wpos_wc_override_failures';

    /** A failure not seen again for this long is forgotten (seconds). */
    private const FAILURE_TTL = 86400; // DAY_IN_SECONDS: written out so the loader has no WordPress constant dependency

    /**
     * Remember that an override failed, for the admin notice. Failures are
     * keyed by template name, so a broken override on every product page is one
     * line, not thousands of writes: the option is only written when the
     * message changes or the entry is stale.
     */
    public static function recordFailure(string $name, string $message): void {
        $failures = get_option(self::FAILURES_OPTION, []);
        $failures = is_array($failures) ? $failures : [];
        $known = $failures[$name] ?? null;

        if (is_array($known) && ($known['message'] ?? '') === $message && (time() - (int) ($known['time'] ?? 0)) < 3600) { // HOUR_IN_SECONDS
            return;
        }

        $failures[$name] = ['message' => mb_substr($message, 0, 500), 'time' => time()];
        update_option(self::FAILURES_OPTION, $failures, false);
    }

    /** An override rendered: it is no longer failing. */
    public static function clearFailure(string $name): void {
        $failures = get_option(self::FAILURES_OPTION, []);
        if (is_array($failures) && isset($failures[$name])) {
            unset($failures[$name]);
            update_option(self::FAILURES_OPTION, $failures, false);
        }
    }

    /**
     * The overrides currently failing.
     *
     * @return array<string,array{message:string,time:int}>
     */
    public static function failures(): array {
        $failures = get_option(self::FAILURES_OPTION, []);
        if (!is_array($failures)) {
            return [];
        }

        return array_filter($failures, static function ($entry): bool {
            return is_array($entry) && (time() - (int) ($entry['time'] ?? 0)) < self::FAILURE_TTL;
        });
    }

    /** admin_notices: say so when a WooCommerce override is failing. */
    public static function renderFailureNotice(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        $failures = self::failures();
        if ($failures === []) {
            return;
        }

        echo '<div class="notice notice-error"><p><strong>WPOS:</strong> a WooCommerce template override failed to render, so your store is showing the standard WooCommerce template for it instead.</p><ul style="list-style:disc;margin-left:20px">';
        foreach ($failures as $name => $entry) {
            printf('<li><code>%s</code>: %s</li>', esc_html((string) $name), esc_html((string) $entry['message']));
        }
        echo '</ul></div>';
    }

    /**
     * Filter callback for wc_get_template.
     *
     * @param string $template       Resolved template path WC was about to load.
     * @param string $template_name  e.g. "single-product.php", "cart/cart.php".
     * @param array  $args           Variables WC extracts into the template scope.
     * @param string $template_path  Theme override directory (usually "woocommerce/").
     * @param string $default_path   Plugin default templates directory.
     * @return string Path to either our shim or the original $template.
     */
    public function filterGetTemplate($template, $template_name, $args, $template_path, $default_path) {
        if (!is_string($template_name) || $template_name === '') {
            return $template;
        }

        $row = $this->registry->find($template_name);
        if (!$row) {
            return $template;
        }

        self::push([
            'name' => $template_name,
            'args' => is_array($args) ? $args : [],
            'row'  => $row,
            'twig' => $this->twig,
            // What WooCommerce was about to load: the shim falls back to it if the override fails.
            'original' => is_string($template) ? $template : '',
        ]);

        return self::shimPath();
    }

    /**
     * Filter callback for wc_get_template_part. WC composes the "template
     * name" we look up from $slug and optional $name.
     *
     * @param string      $template Resolved part path.
     * @param string      $slug     e.g. "content", "cart/cart-item".
     * @param string|null $name     e.g. "product".
     * @return string
     */
    public function filterGetTemplatePart($template, $slug, $name = null) {
        if (!is_string($slug) || $slug === '') {
            return $template;
        }

        $template_name = ($name !== null && $name !== '')
            ? "{$slug}-{$name}.php"
            : "{$slug}.php";

        $row = $this->registry->find($template_name);
        if (!$row) {
            return $template;
        }

        self::push([
            'name' => $template_name,
            'args' => [],
            'row'  => $row,
            'twig' => $this->twig,
            'original' => is_string($template) ? $template : '',
        ]);

        return self::shimPath();
    }

    /**
     * Path to the render shim PHP file that WC will include().
     */
    public static function shimPath(): string {
        return WPOS_PATH . 'src/WooCommerce/render-override.php';
    }

    /**
     * Push a frame onto the stack. Public so the filter callbacks (above)
     * and tests can prime it.
     *
     * @param array<string,mixed> $frame
     */
    public static function push(array $frame): void {
        self::$stack[] = $frame;
    }

    /**
     * Pop the most recent frame the shim should render. Returns null if the
     * stack is empty (which only happens if something called the shim path
     * directly without our filter firing — defensive).
     *
     * @return array<string,mixed>|null
     */
    public static function pop(): ?array {
        if (empty(self::$stack)) {
            return null;
        }
        return array_pop(self::$stack);
    }

    /**
     * Whether WooCommerce is loaded right now. Checked at hook-attach time
     * AND inside the shim, so an unusual deactivation mid-request can't
     * crash a render.
     */
    public static function isWooCommerceActive(): bool {
        return class_exists('WooCommerce') || function_exists('WC');
    }
}
