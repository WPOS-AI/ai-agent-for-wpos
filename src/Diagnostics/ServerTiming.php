<?php
/**
 * Server-Timing header (PG-020)
 *
 * Some uncached requests take 3-22 s while most take under a second, and there
 * was no way to see which part of the request the time went to. When enabled,
 * this adds a standard `Server-Timing` response header (visible in the browser
 * dev tools' Network > Timing tab and in `curl -I`) that splits a request into
 * the phases WPOS owns:
 *
 *   wpos-boot     plugin bootstrap (file load + Core\Plugin construction)
 *   wpos-snippet  code-snippet execution (count + total)
 *   wpos-theme    theme / template output, from template_include to shutdown
 *   wpos-widget   WPOS widget renders (count + total)
 *   wpos-ds       datasource queries (count + total)
 *   wpos-seo      WPOS SEO <head> output
 *   wpos-ocache   object cache hits / misses (when the cache exposes them)
 *   wpos-db       number of database queries
 *   wpos-total    wall time since PHP started the request
 *
 * WHO SEES IT. Timing data is a mild information leak (it shows what a page
 * does and how long it takes), so it is never sent to an anonymous visitor
 * unless someone explicitly asked for that:
 *
 *   - WPOS_SERVER_TIMING (wp-config.php constant)
 *       unset / 'admins'  default: logged-in administrators only
 *       true / 'all'      every request (explicit opt-in)
 *       false / 'off'     never, and nothing is measured
 *   - an administrator always gets it in the default mode;
 *   - anyone else only with `?wpos_timing=<key>` or `X-WPOS-Timing: <key>`
 *     matching the WPOS_SERVER_TIMING_KEY constant (no key configured = no
 *     anonymous access at all). Such responses are also marked no-store so an
 *     edge cache cannot hand the header to the next visitor;
 *   - the `wpos_server_timing_enabled` filter has the final say.
 *
 * COST WHEN OFF. The decision to measure ("arm") is made once at plugin load
 * from cheap request facts: the constant, the presence of a logged-in cookie,
 * the debug query/header, or a filter already registered. An anonymous visitor
 * without any of those leaves the class unarmed: no hooks are added, no output
 * buffer is opened, and every start()/stop()/measure() call is a single static
 * bool check. Whether the header is actually SENT is decided later, once the
 * current user is known; arming alone never emits anything.
 *
 * @package WPOS\Diagnostics
 */

namespace WPOS\Diagnostics;

defined('ABSPATH') || exit;

final class ServerTiming
{
    public const MODE_OFF    = 'off';
    public const MODE_ADMINS = 'admins';
    public const MODE_ALL    = 'all';

    public const QUERY_ARG = 'wpos_timing';
    public const HEADER    = 'HTTP_X_WPOS_TIMING';

    /** Phases in header order, with their human labels. */
    private const PHASES = [
        'boot'    => 'WPOS bootstrap',
        'snippet' => 'Snippets',
        'theme'   => 'Theme/template',
        'widget'  => 'Widget render',
        'ds'      => 'Datasource queries',
        'seo'     => 'SEO head',
    ];

    /** Phases whose description carries the call count. */
    private const COUNTED = ['snippet' => true, 'widget' => true, 'ds' => true];

    /** True when this request is being measured. Checked first by every call. */
    private static bool $armed = false;

    private static string $mode = self::MODE_ADMINS;

    /** @var array<string,array{dur:float,count:int,depth:int,since:int}> durations in ms */
    private static array $timers = [];

    private static bool $emitted = false;

    private static int $obLevel = -1;

    /**
     * Decide whether to measure this request and, if so, register the hooks.
     * Called once from the plugin loader, right after the autoloader.
     *
     * @param float $pluginStart microtime(true) taken at the top of the main plugin file.
     */
    public static function boot(float $pluginStart): void
    {
        self::$mode = self::resolveMode(\defined('WPOS_SERVER_TIMING') ? \constant('WPOS_SERVER_TIMING') : null);
        if (self::$mode === self::MODE_OFF) {
            return;
        }

        $loggedInCookie = \defined('LOGGED_IN_COOKIE') ? (string) \constant('LOGGED_IN_COOKIE') : null;
        $hasFilter      = \function_exists('has_filter') && \has_filter('wpos_server_timing_enabled') !== false;
        if (!self::shouldArm(self::$mode, $_COOKIE, $_GET, $_SERVER, $hasFilter, $loggedInCookie)) {
            return;
        }

        self::$armed = true;
        self::add('boot', (\microtime(true) - $pluginStart) * 1000.0);

        \add_filter('template_include', [self::class, 'onTemplateInclude'], PHP_INT_MAX);
        \add_action('shutdown', [self::class, 'onShutdown'], 0);
        \add_filter('rest_post_dispatch', [self::class, 'onRestPostDispatch'], PHP_INT_MAX, 1);
    }

    /**
     * Normalise the WPOS_SERVER_TIMING constant.
     *
     * @param mixed $value the constant's value, or null when it is not defined.
     */
    public static function resolveMode($value): string
    {
        if ($value === null) {
            return self::MODE_ADMINS;
        }
        if ($value === true || $value === 1) {
            return self::MODE_ALL;
        }
        if ($value === false || $value === 0) {
            return self::MODE_OFF;
        }
        $value = \strtolower(\trim((string) $value));
        if (\in_array($value, ['all', 'on', 'true', '1', 'yes'], true)) {
            return self::MODE_ALL;
        }
        if (\in_array($value, ['off', 'false', '0', 'no', 'none', ''], true)) {
            return self::MODE_OFF;
        }
        return self::MODE_ADMINS;
    }

    /**
     * Cheap, pre-authentication guess: could this request end up emitting?
     * Never emits on its own; a false positive only costs measurement.
     *
     * @param array<string,mixed> $cookies
     * @param array<string,mixed> $query
     * @param array<string,mixed> $server
     */
    public static function shouldArm(string $mode, array $cookies, array $query, array $server, bool $hasFilter, ?string $loggedInCookie): bool
    {
        if ($mode === self::MODE_OFF) {
            return false;
        }
        if ($mode === self::MODE_ALL || $hasFilter) {
            return true;
        }
        if (isset($query[self::QUERY_ARG]) || isset($server[self::HEADER])) {
            return true;
        }
        if ($loggedInCookie !== null && $loggedInCookie !== '') {
            return isset($cookies[$loggedInCookie]);
        }
        foreach ($cookies as $name => $_) {
            if (\strncmp((string) $name, 'wordpress_logged_in_', 20) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Why this response may carry the header: 'all', 'admin', 'key', or ''
     * when it must not. Pure, so the access rules are unit-testable.
     */
    public static function decideEmit(string $mode, bool $isAdmin, string $configuredKey, string $providedKey): string
    {
        if ($mode === self::MODE_OFF) {
            return '';
        }
        if ($mode === self::MODE_ALL) {
            return 'all';
        }
        if ($isAdmin) {
            return 'admin';
        }
        if ($configuredKey !== '' && $providedKey !== '' && \hash_equals($configuredKey, $providedKey)) {
            return 'key';
        }
        return '';
    }

    public static function isArmed(): bool
    {
        return self::$armed;
    }

    /** Begin a phase. Re-entrant: nested calls count but only the outermost is timed. */
    public static function start(string $name): void
    {
        if (!self::$armed) {
            return;
        }
        if (!isset(self::$timers[$name])) {
            self::$timers[$name] = ['dur' => 0.0, 'count' => 0, 'depth' => 0, 'since' => 0];
        }
        $t = &self::$timers[$name];
        $t['count']++;
        if ($t['depth']++ === 0) {
            $t['since'] = \hrtime(true);
        }
    }

    public static function stop(string $name): void
    {
        if (!self::$armed || !isset(self::$timers[$name])) {
            return;
        }
        $t = &self::$timers[$name];
        if ($t['depth'] > 0 && --$t['depth'] === 0) {
            $t['dur'] += (\hrtime(true) - $t['since']) / 1e6;
        }
    }

    /**
     * Run $fn inside a phase and return its result. When not armed this is a
     * plain call.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function measure(string $name, callable $fn)
    {
        if (!self::$armed) {
            return $fn();
        }
        self::start($name);
        try {
            return $fn();
        } finally {
            self::stop($name);
        }
    }

    /**
     * Wrap every callback that $register adds to $hook at $priorities in a
     * phase, by adding a start marker before and a stop marker after them at
     * the same priorities (callbacks at one priority run in the order they were
     * added). Used for the SEO <head>, whose output is spread over hooks.
     *
     * @param int[] $priorities
     */
    public static function bracket(string $hook, array $priorities, string $name, callable $register): void
    {
        if (!self::$armed) {
            $register();
            return;
        }
        $start = static function () use ($name): void { self::start($name); };
        $stop  = static function () use ($name): void { self::stop($name); };
        foreach ($priorities as $p) {
            \add_action($hook, $start, $p);
        }
        $register();
        foreach ($priorities as $p) {
            \add_action($hook, $stop, $p);
        }
    }

    /**
     * Front end: the template is about to be included. Start the theme phase and
     * buffer the page so the header can still be sent after the body (widgets,
     * SEO head) has been rendered.
     *
     * @param mixed $template
     * @return mixed
     */
    public static function onTemplateInclude($template)
    {
        if (self::$armed && self::$obLevel < 0 && !\headers_sent()) {
            self::start('theme');
            \ob_start();
            self::$obLevel = \ob_get_level();
        }
        return $template;
    }

    /**
     * Runs at shutdown priority 0, before WordPress flushes the output buffers
     * (wp_ob_end_flush_all at priority 1), so headers are still open.
     */
    public static function onShutdown(): void
    {
        if (!self::$armed || self::$emitted || self::$obLevel < 0 || \headers_sent()) {
            return;
        }
        while ((self::$timers['theme']['depth'] ?? 0) > 0) {
            self::stop('theme');
        }
        $reason = self::emitReason();
        if ($reason === '') {
            return;
        }
        self::$emitted = true;
        \header('Server-Timing: ' . self::headerValue(), false);
        if (self::needsNoStore($reason)) {
            \header('Cache-Control: no-store, private');
        }
    }

    /**
     * REST: attach the header to the response object.
     *
     * @param mixed $response
     * @return mixed
     */
    public static function onRestPostDispatch($response)
    {
        if (!self::$armed || self::$emitted || !\is_object($response) || !\method_exists($response, 'header')) {
            return $response;
        }
        $reason = self::emitReason();
        if ($reason === '') {
            return $response;
        }
        self::$emitted = true;
        $response->header('Server-Timing', self::headerValue());
        if (self::needsNoStore($reason)) {
            $response->header('Cache-Control', 'no-store, private');
        }
        return $response;
    }

    /**
     * Must a response carrying the header be kept out of shared caches? Yes for
     * every reason except 'all' (then every visitor gets timings anyway): a key,
     * an admin, or only the wpos_server_timing_enabled filter enabled it, and an
     * edge cache must not hand those timings to the next visitor.
     */
    public static function needsNoStore(string $reason): bool
    {
        return $reason !== '' && $reason !== 'all';
    }

    /** The emission decision for the live request (user is known by now). */
    private static function emitReason(): string
    {
        $isAdmin  = \function_exists('current_user_can') && \current_user_can('manage_options');
        $key      = \defined('WPOS_SERVER_TIMING_KEY') ? (string) \constant('WPOS_SERVER_TIMING_KEY') : '';
        $provided = $_GET[self::QUERY_ARG] ?? ($_SERVER[self::HEADER] ?? '');
        $provided = \is_string($provided) ? $provided : '';

        $reason = self::decideEmit(self::$mode, $isAdmin, $key, $provided);

        /**
         * Final say on whether this response carries the Server-Timing header.
         *
         * @param bool   $enabled current decision.
         * @param string $reason  'all', 'admin', 'key' or '' (not allowed).
         */
        $enabled = (bool) \apply_filters('wpos_server_timing_enabled', $reason !== '', $reason);
        if (!$enabled) {
            return '';
        }
        return $reason !== '' ? $reason : 'filter';
    }

    /** Build the header for the live request. */
    public static function headerValue(): string
    {
        $extra = [];

        global $wp_object_cache;
        if (\is_object($wp_object_cache) && isset($wp_object_cache->cache_hits, $wp_object_cache->cache_misses)) {
            $extra['ocache'] = \sprintf(
                'Object cache%s hits=%d misses=%d',
                (\function_exists('wp_using_ext_object_cache') && \wp_using_ext_object_cache()) ? ' (persistent)' : '',
                (int) $wp_object_cache->cache_hits,
                (int) $wp_object_cache->cache_misses
            );
        }

        global $wpdb;
        if (\is_object($wpdb) && isset($wpdb->num_queries)) {
            $extra['db'] = 'DB queries=' . (int) $wpdb->num_queries;
        }

        $total = isset($_SERVER['REQUEST_TIME_FLOAT'])
            ? (\microtime(true) - (float) $_SERVER['REQUEST_TIME_FLOAT']) * 1000.0
            : null;

        return self::format(self::$timers, $extra, $total);
    }

    /**
     * Pure formatter.
     *
     * @param array<string,array{dur:float,count:int}> $timers
     * @param array<string,string>                     $extra  name => description (no duration)
     */
    public static function format(array $timers, array $extra, ?float $totalMs): string
    {
        $parts = [];
        foreach (self::PHASES as $name => $label) {
            if (!isset($timers[$name])) {
                continue;
            }
            $desc = $label;
            if (isset(self::COUNTED[$name])) {
                $desc .= ' (' . (int) $timers[$name]['count'] . ')';
            }
            $parts[] = \sprintf('wpos-%s;dur=%.1f;desc="%s"', $name, (float) $timers[$name]['dur'], self::quote($desc));
        }
        foreach ($extra as $name => $desc) {
            $parts[] = \sprintf('wpos-%s;desc="%s"', \preg_replace('/[^a-z0-9_-]/', '', \strtolower($name)), self::quote($desc));
        }
        if ($totalMs !== null) {
            $parts[] = \sprintf('wpos-total;dur=%.1f;desc="Total"', $totalMs);
        }
        return \implode(', ', $parts);
    }

    /** Keep a description a valid quoted-string with no header injection. */
    private static function quote(string $s): string
    {
        return \str_replace(['\\', '"'], ['\\\\', '\\"'], (string) \preg_replace('/[\x00-\x1f\x7f]/', '', $s));
    }

    /** Add a pre-measured duration to a phase. */
    public static function add(string $name, float $ms): void
    {
        if (!self::$armed) {
            return;
        }
        if (!isset(self::$timers[$name])) {
            self::$timers[$name] = ['dur' => 0.0, 'count' => 0, 'depth' => 0, 'since' => 0];
        }
        self::$timers[$name]['dur'] += $ms;
        self::$timers[$name]['count']++;
    }

    /**
     * @internal tests only.
     * @return array<string,array{dur:float,count:int,depth:int,since:int}>
     */
    public static function timers(): array
    {
        return self::$timers;
    }

    /** @internal tests only. */
    public static function reset(bool $armed = false, string $mode = self::MODE_ADMINS): void
    {
        self::$armed   = $armed;
        self::$mode    = $mode;
        self::$timers  = [];
        self::$emitted = false;
        self::$obLevel = -1;
    }
}
