<?php
/**
 * Cache Manager
 *
 * Multi-layer caching system for widget rendering performance
 *
 * @package WPOS
 */

namespace WPOS\Cache;

defined('ABSPATH') || exit;

/**
 * Cache Manager - Auto-detects and uses best available cache backend
 */
class CacheManager {

    /**
     * Cache backend type
     *
     * @var string 'redis', 'memcached', 'transient'
     */
    private string $backend;

    /**
     * Redis connection (a \Redis; typed `object` so a test can hand in a
     * fake without declaring a global class that collides with the extension)
     *
     * @var \Redis|object|null
     */
    private ?object $redis = null;

    /**
     * Memcached connection (a \Memcached; typed `object` for the same reason)
     *
     * @var \Memcached|object|null
     */
    private ?object $memcached = null;

    /**
     * Cache statistics
     *
     * @var array
     */
    private array $stats = [
        'hits' => 0,
        'misses' => 0,
        'sets' => 0,
        'deletes' => 0,
    ];

    /**
     * Option remembering shared backends that refused a connection:
     * [ 'redis:127.0.0.1:6379' => expiry unix time ]. An option rather than a
     * cached value, so it never touches the backend that is down. Autoloaded,
     * so reading it costs nothing on a request.
     */
    public const BACKEND_DOWN_OPTION = 'wpos_cache_backend_down';

    /**
     * How long a failed connect is remembered across requests: exponential
     * backoff from the first failure (15 s, 30 s, 60 s ... capped at 5 min), so
     * one slow answer from a loaded but healthy Redis costs a quarter minute of
     * transients, not five minutes, while a really dead server is probed ever
     * more rarely. The failure count survives expiry and is reset by a success.
     */
    private const BACKEND_DOWN_BASE_TTL = 15;
    private const BACKEND_DOWN_MAX_TTL = 300;

    /** A down record is kept (for recovery detection) this long past its expiry. */
    private const BACKEND_DOWN_KEEP = 86400;

    /** Bounds of every timeout (seconds), whatever a filter or constant says. */
    private const TIMEOUT_MIN = 0.05;
    private const TIMEOUT_MAX = 5.0;

    /**
     * Option holding the key epoch of the shared backends (Redis, Memcached).
     * Every key they store carries it, so bumping it (recovery) makes every
     * earlier entry unreachable at once: no SCAN, no pattern delete, nothing
     * that can fail halfway. The orphaned entries expire by their TTL. An
     * option of the current site, autoloaded, so per site on a network.
     */
    public const CACHE_EPOCH_OPTION = 'wpos_cache_epoch';

    /**
     * Every key family CacheManager writes. The transient fallback stores the
     * same names, and recovery deletes exactly these, never "everything that
     * starts with ewb_": other ewb_ transients (the RateLimiter's
     * ewb_ratelimit_* counters, ewb_api_* API responses) are not this cache.
     */
    public const CACHE_KEY_FAMILIES = [
        'ewb_widget_def_',
        'ewb_widget_name_',
        'ewb_ds_',
        'ewb_control_css_',
        'ewb_responsive_css_',
    ];

    /**
     * Epoch per blog id, read once per request.
     *
     * @var array<int,string>
     */
    private static array $epochCache = [];

    /**
     * Clients that failed at runtime in this request, so every instance that
     * still holds one stops using it (an instance made before the demotion
     * otherwise paid its own failing op, up to a full read timeout).
     *
     * @var list<object>
     */
    private static array $deadClients = [];

    /**
     * Set when this request fell back to transients because of a server error
     * reply (OOM, READONLY, NOPERM ...) from a Redis/Memcached that is still
     * up, and still holds what earlier requests wrote. From then on an
     * invalidation reaches only transients, so EVERY one bumps the key epoch
     * (one autoloaded option write, no server I/O, only in this degraded
     * state) to make everything in the server unreachable, including what
     * other processes that are back on Redis wrote under an earlier bumped
     * epoch. A single bump is not enough in a long-running process (WP-CLI,
     * Action Scheduler): other workers repopulate under the new epoch, and a
     * later invalidation here would not reach those copies.
     * Cleared by a re-probe that gets the shared backend back (see below).
     */
    private static bool $staleSharedEntries = false;

    /**
     * When this process fell back to transients because of a runtime failure
     * (unix time), or null. A process that lives longer than the re-probe
     * window (REPROBE_AFTER) tries the shared backend again instead of staying
     * on transients for its whole life.
     */
    private static ?int $demotedAt = null;

    /** Bumped on every re-probe so instances built earlier adopt the new shared decision. */
    private static int $generation = 0;

    private int $seenGeneration = 0;

    /**
     * Consecutive times this process went back to the shared backend on a
     * re-probe and was demoted again: doubles the next window (capped at 300 s)
     * so a server that answers PING but refuses writes (sustained OOM) does not
     * get a full recovery, and a site-wide CSS generation bump, every 15 s.
     */
    private static int $reprobeStrikes = 0;

    /** True once a re-probe returned to the shared backend; the next runtime demotion then counts as a strike. */
    private static bool $returnedOnReprobe = false;

    /** Set by initializeRedis()/initializeMemcached() when they already ran recoverSharedBackend(), so a re-probe does not run it twice. */
    private bool $recoveredOnConnect = false;

    /** Seconds in the degraded state before a process re-probes (filter wpos_cache_reprobe_seconds, clamped 1..300). */
    private const REPROBE_AFTER = 15;

    /**
     * The backend decision and live connection, shared by every CacheManager
     * in the request: the class is instantiated in several places and each
     * used to run its own connect (a full timeout each on a host that has the
     * Redis extension but no server).
     *
     * @var array{backend:string,redis:?object,memcached:?object}|null
     */
    private static ?array $shared = null;

    /**
     * Test seam: ['redis' => callable():object, 'memcached' => callable():object].
     * A factory also makes that backend count as installed.
     *
     * @var array<string,callable>
     */
    private static array $clientFactories = [];

    /**
     * Constructor - auto-detects best cache backend
     */
    public function __construct() {
        $this->seenGeneration = self::$generation;
        if (self::$shared === null) {
            $this->backend = $this->detectBackend();
            $this->initializeBackend();
            self::$shared = [
                'backend'   => $this->backend,
                'redis'     => $this->redis,
                'memcached' => $this->memcached,
            ];
            return;
        }

        $this->backend   = self::$shared['backend'];
        $this->redis     = self::$shared['redis'];
        $this->memcached = self::$shared['memcached'];
    }

    /**
     * Forget the per-request backend decision (tests; a deliberate reconnect).
     *
     * @internal Tests and deliberate reconnects only.
     * @param array<string,callable> $clientFactories Test seam, see $clientFactories
     */
    public static function resetSharedState(array $clientFactories = []): void {
        self::$shared = null;
        self::$deadClients = [];
        self::$staleSharedEntries = false;
        self::$demotedAt = null;
        self::$generation = 0;
        self::$epochCache = [];
        self::$reprobeStrikes = 0;
        self::$returnedOnReprobe = false;
        self::$clientFactories = $clientFactories;
    }

    /**
     * Detect the best available cache backend
     *
     * Priority: Redis > Memcached > WordPress Transients. A backend whose
     * server refused a connection in the last few minutes is skipped.
     *
     * @return string Backend type
     */
    private function detectBackend(): string {
        // Redis present but down means transients, never Memcached: the same
        // answer for the request that saw the failure, for every request until
        // the backoff expires, and for each re-probe. Falling through to
        // Memcached would split the cache across two stores (and Memcached has
        // no pattern delete, so invalidations would be lost).
        if (isset(self::$clientFactories['redis']) || class_exists('Redis')) {
            return $this->isMarkedDown($this->redisTarget()['id']) ? 'transient' : 'redis';
        }

        if (isset(self::$clientFactories['memcached']) || class_exists('Memcached')) {
            if (!$this->isMarkedDown($this->memcachedTarget()['id'])) {
                return 'memcached';
            }
        }

        // Fallback to WordPress transients
        return 'transient';
    }

    /**
     * Initialize the detected backend
     */
    private function initializeBackend(): void {
        switch ($this->backend) {
            case 'redis':
                $this->initializeRedis();
                break;

            case 'memcached':
                $this->initializeMemcached();
                break;

            case 'transient':
                // No initialization needed for transients
                break;
        }
    }

    /** @return array{id:string,host:string,port:int} */
    private function redisTarget(): array {
        $host = defined('WP_REDIS_HOST') ? (string) WP_REDIS_HOST : '127.0.0.1';
        $port = defined('WP_REDIS_PORT') ? (int) WP_REDIS_PORT : 6379;
        return ['id' => 'redis:' . $host . ':' . $port, 'host' => $host, 'port' => $port];
    }

    /** @return array{id:string,host:string,port:int} */
    private function memcachedTarget(): array {
        $host = defined('WP_MEMCACHED_HOST') ? (string) WP_MEMCACHED_HOST : '127.0.0.1';
        $port = defined('WP_MEMCACHED_PORT') ? (int) WP_MEMCACHED_PORT : 11211;
        return ['id' => 'memcached:' . $host . ':' . $port, 'host' => $host, 'port' => $port];
    }

    private function isLocalHost(string $host): bool {
        return $host === '' || $host[0] === '/' || strpos($host, 'unix://') === 0
            || in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
    }

    /**
     * Connect timeout in seconds, always within [0.05, 5.0].
     *
     * Default 0.25 s for loopback and unix sockets; 1.0 s for any other host
     * and for TLS (a remote or TLS Redis such as ElastiCache or Upstash cannot
     * answer a handshake in 250 ms). WP_REDIS_TIMEOUT replaces the default; the
     * wpos_cache_{redis,memcached}_timeout filter wins; a value of 0 or
     * less falls back to the default; the result is then clamped, so a filter
     * returning 30 cannot bring the stall back.
     */
    private function connectTimeout(string $kind): float {
        $target = $kind === 'redis' ? $this->redisTarget() : $this->memcachedTarget();
        $remote = !$this->isLocalHost($target['host']) || preg_match('#^(tls|ssl|rediss)://#i', $target['host']) === 1;
        $default = $remote ? 1.0 : 0.25;
        if ($kind === 'redis' && defined('WP_REDIS_TIMEOUT') && (float) WP_REDIS_TIMEOUT > 0) {
            $default = (float) WP_REDIS_TIMEOUT;
        }
        return $this->clampTimeout(apply_filters('wpos_cache_' . $kind . '_timeout', $default), $default);
    }

    /**
     * Read (and send) timeout in seconds, same bounds. Without it phpredis uses
     * default_socket_timeout (often 60 s) for auth/select/ping and every op, so
     * a server that accepts TCP but does not answer would still hang a request.
     * Default 1.0 s; WP_REDIS_READ_TIMEOUT replaces it; filter
     * wpos_cache_{redis,memcached}_read_timeout wins.
     */
    private function readTimeout(string $kind): float {
        $default = 1.0;
        if ($kind === 'redis' && defined('WP_REDIS_READ_TIMEOUT') && (float) WP_REDIS_READ_TIMEOUT > 0) {
            $default = (float) WP_REDIS_READ_TIMEOUT;
        }
        return $this->clampTimeout(apply_filters('wpos_cache_' . $kind . '_read_timeout', $default), $default);
    }

    /** @param mixed $value */
    private function clampTimeout($value, float $default): float {
        $t = is_numeric($value) ? (float) $value : 0.0;
        if ($t <= 0) {
            $t = $default;
        }
        return min(max($t, self::TIMEOUT_MIN), self::TIMEOUT_MAX);
    }

    private function isMarkedDown(string $id): bool {
        $down = get_option(self::BACKEND_DOWN_OPTION, []);
        if (!is_array($down) || !isset($down[$id])) {
            return false;
        }
        return $this->downUntil($down[$id]) > time();
    }

    /** @param mixed $entry int expiry (legacy) or ['until'=>int,'fails'=>int] */
    private function downUntil($entry): int {
        return is_array($entry) ? (int) ($entry['until'] ?? 0) : (int) $entry;
    }

    /** @param mixed $entry */
    private function downFails($entry): int {
        return is_array($entry) ? max(1, (int) ($entry['fails'] ?? 1)) : 1;
    }

    /** True while a down record (live or expired, not yet cleared by a success) exists. */
    private function hasDownRecord(string $id): bool {
        $down = get_option(self::BACKEND_DOWN_OPTION, []);
        return is_array($down) && isset($down[$id]);
    }

    /**
     * Remember (or, once it works again, forget) a failed connect. Writes the
     * option only when something changes, so a healthy host never writes.
     */
    private function markBackend(string $id, bool $down): void {
        $stored = get_option(self::BACKEND_DOWN_OPTION, []);
        $list = is_array($stored) ? $stored : [];
        $now = time();
        foreach ($list as $key => $entry) {
            if ($this->downUntil($entry) + self::BACKEND_DOWN_KEEP <= $now) {
                unset($list[$key]);
            }
        }
        if ($down) {
            if (isset($list[$id]) && $this->downUntil($list[$id]) > $now) {
                // Already down and inside its window: another worker saw the
                // same outage. The step advances at most once per window, so
                // ten workers hitting one blip do not climb to the 5 minute step.
                return;
            }
            $fails = isset($list[$id]) ? $this->downFails($list[$id]) + 1 : 1;
            $ttl = min(self::BACKEND_DOWN_MAX_TTL, self::BACKEND_DOWN_BASE_TTL * (2 ** min($fails - 1, 8)));
            $list[$id] = ['until' => $now + $ttl, 'fails' => $fails];
        } else {
            unset($list[$id]);
        }
        if ($list !== $stored && !($list === [] && !is_array($stored))) {
            update_option(self::BACKEND_DOWN_OPTION, $list, true);
        }
    }

    /**
     * The shared backend answered again after a failure was recorded.
     * Everything written or invalidated while it was marked down went to
     * transients and never reached it, so what it still holds can be stale
     * (widget definitions live for an hour, data-source results for 15
     * minutes). A new key epoch makes all of it unreachable at once (it expires
     * by TTL), the control-CSS cache is retired, and the transient copies from
     * the outage are dropped. Nothing here talks to the server, so it cannot
     * fail halfway, and a renamed or disabled SCAN or a huge shared keyspace
     * does not matter.
     */
    private function recoverSharedBackend(): void {
        self::bumpEpoch();
        self::bumpCssGeneration();
        $this->deleteCacheTransients();
    }

    /**
     * Known limitation (documented, #553 review): transient copies carry no
     * key epoch. Copies written during one fallback are dropped here on
     * recovery and on a re-probe that returns to the shared backend, but a
     * transient written in one request and read after a LATER error-reply
     * demotion (no recovery in between) can still be served for its TTL. With
     * a persistent object cache (wp_using_ext_object_cache()) transients are
     * not rows in the options table and the LIKE delete below removes nothing;
     * they expire by TTL. Tagging transient values with the epoch would close
     * both, at the price of an on-disk format that older plugin versions
     * cannot read back on a rollback.
     *
     * Delete the transient copies of this cache's key families, and only
     * those. Security and bookkeeping transients with an ewb_ name
     * (ewb_ratelimit_*, ewb_api_*) are never touched.
     */
    private static function deleteCacheTransients(): void {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'query') || !method_exists($wpdb, 'esc_like')) {
            return;
        }
        foreach (self::CACHE_KEY_FAMILIES as $family) {
            foreach (['_transient_', '_transient_timeout_'] as $stem) {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like($stem . $family) . '%'
                ));
            }
        }
    }

    /**
     * Make every entry of this cache unreachable on every backend, without
     * probing one: a new key epoch (Redis, Memcached) and the family-scoped
     * transient delete. Used by the stored-name migration, because entries a
     * pre-rename build wrote hold serialized objects of classes that no longer
     * exist (they unserialize as __PHP_Incomplete_Class).
     */
    public static function retireAllEntries(): void {
        self::bumpEpoch();
        self::deleteCacheTransients();
    }

    /** The current key epoch ('' until the first recovery), read once per request. */
    private static function epoch(): string {
        $blog = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        if (!isset(self::$epochCache[$blog])) {
            $stored = get_option(self::CACHE_EPOCH_OPTION, false);
            if ($stored === false) {
                // Seed it, autoloaded: a missing option is a query per request
                // on a host without a persistent object cache (notoptions
                // only lives in that cache).
                add_option(self::CACHE_EPOCH_OPTION, '', '', true);
                $stored = '';
            }
            self::$epochCache[$blog] = (string) $stored;
        }
        return self::$epochCache[$blog];
    }

    private static function bumpEpoch(): void {
        $epoch = bin2hex(random_bytes(4));
        update_option(self::CACHE_EPOCH_OPTION, $epoch, true);
        $blog = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        self::$epochCache[$blog] = $epoch;
    }

    /**
     * Initialize Redis connection
     *
     * Any failure (connect, auth, dead server) falls back to transients so the
     * plugin works on hosts where the PHP Redis extension exists but the server
     * requires auth or is misconfigured (e.g. Bluehost).
     */
    private function initializeRedis(): void {
        $target = $this->redisTarget();
        $host = $target['host'];
        $port = $target['port'];

        // A unix socket that is not there cannot accept a connection; skip the
        // connect (and its timeout) outright. Not remembered: the file may
        // appear, and the check is free.
        $socket = strpos($host, 'unix://') === 0 ? substr($host, 7) : ($host !== '' && $host[0] === '/' ? $host : null);
        if ($socket !== null && !file_exists($socket)) {
            $this->demoteToTransient();
            return;
        }

        try {
            $factory = self::$clientFactories['redis'] ?? null;
            $this->redis = $factory ? $factory() : new \Redis();

            // A unix socket is passed as the path (phpredis wants port 0 with
            // it); the sixth argument is the read timeout.
            if (!$this->redis->connect($socket ?? $host, $socket !== null ? 0 : $port, $this->connectTimeout('redis'), null, 0, $this->readTimeout('redis'))) {
                $this->markBackend($target['id'], true);
                $this->demoteToTransient();
                return;
            }

            // Honor standard wp-redis / redis-cache config when present.
            $password = defined('WP_REDIS_PASSWORD') ? WP_REDIS_PASSWORD
                : (defined('WP_REDIS_AUTH') ? WP_REDIS_AUTH : null);
            if (!empty($password)) {
                $this->redis->auth($password);
            }
            if (defined('WP_REDIS_DATABASE')) {
                $this->redis->select((int) WP_REDIS_DATABASE);
            }

            // Probe the connection. NOAUTH, dead servers, wrong DB, etc. all
            // throw here and get caught below — guarantees we never commit to
            // a Redis backend that can't actually serve a request.
            $this->redis->ping();

            $prefix = defined('WP_REDIS_PREFIX') ? (string) WP_REDIS_PREFIX : 'ewb_';
            if ($this->hasDownRecord($target['id'])) {
                $this->recoverSharedBackend();
                $this->recoveredOnConnect = true;
            }
            $this->redis->setOption(defined('Redis::OPT_PREFIX') ? \Redis::OPT_PREFIX : 2, $prefix);
            $this->markBackend($target['id'], false);
        } catch (\Throwable $e) {
            $this->markBackend($target['id'], true);
            $this->demoteToTransient();
        }
    }

    /**
     * Demote the active backend to WordPress transients.
     *
     * Called from init when Redis/Memcached can't be reached, and from runtime
     * ops when a previously-healthy connection throws — so a Redis outage mid-
     * request becomes a cache miss instead of a fatal HTTP 500.
     */
    private function demoteToTransient(): void {
        $this->backend = 'transient';
        $this->redis = null;
        $this->memcached = null;
        if (self::$shared !== null) {
            // Other instances in this request must not keep using a dead connection.
            self::$shared = ['backend' => 'transient', 'redis' => null, 'memcached' => null];
        }
    }

    /**
     * A runtime failure on a connection that worked at init: remember the
     * server as down (so the next request does not reconnect and pay the same
     * timeout), retire the client for every instance in this request, and fall
     * back to transients.
     */
    private function runtimeFailure(\Throwable $e): void {
        if ($this->backend === 'redis') {
            $id = $this->redisTarget()['id'];
            if ($this->redis) { self::$deadClients[] = $this->redis; }
        } elseif ($this->backend === 'memcached') {
            $id = $this->memcachedTarget()['id'];
            if ($this->memcached) { self::$deadClients[] = $this->memcached; }
        } else {
            return;
        }
        // A server error reply (out of memory, read-only replica, missing
        // permission) says nothing about reachability: this request falls back
        // to transients, the next one tries the server again. Only a
        // connection-level failure is remembered across requests.
        if (self::isConnectionFailure($e)) {
            try {
                $this->markBackend($id, true);
            } catch (\Throwable $ignored) {
                // Bookkeeping must never turn a cache miss into an error.
            }
        } else {
            self::$staleSharedEntries = true;
        }
        if (self::$returnedOnReprobe) {
            // Demoted again after a re-probe brought this process back: back off.
            self::$reprobeStrikes = min(self::$reprobeStrikes + 1, 5);
            self::$returnedOnReprobe = false;
        }
        self::$demotedAt = self::now();
        $this->demoteToTransient();
    }

    /**
     * Called by every invalidation that is about to run against transients.
     * While this process has left a live shared backend behind (error-reply
     * demotion), the copies of what is being invalidated are still readable
     * there, and other processes keep writing to it under the current epoch:
     * retire them all by bumping the epoch, every time. The flag is only
     * cleared by a re-probe that returns to the shared backend.
     */
    private function retireSharedEntriesIfStranded(): void {
        if (!self::$staleSharedEntries) {
            return;
        }
        self::bumpEpoch();
    }

    /** Current unix time; the 'clock' test seam makes the re-probe window testable. */
    private static function now(): int {
        return isset(self::$clientFactories['clock']) ? (int) (self::$clientFactories['clock'])() : time();
    }

    private function reprobeAfter(): int {
        $v = apply_filters('wpos_cache_reprobe_seconds', self::REPROBE_AFTER);
        $base = (int) min(max(is_numeric($v) ? (int) $v : self::REPROBE_AFTER, 1), 300);
        return (int) min($base * (2 ** self::$reprobeStrikes), 300);
    }

    /**
     * A process that stayed degraded past the window tries the shared backend
     * again (a fresh decision and connection, so it costs at most one connect
     * timeout per window, and none while the failure record is in force). Back
     * on the shared backend after an error-reply demotion, what this process
     * wrote or invalidated meanwhile went to transients only, so the same
     * recovery as after an outage runs: new epoch, CSS generation, cache
     * transients dropped. Normal requests never live this long.
     */
    private function reprobeIfDue(): void {
        if (self::$demotedAt === null || self::now() - self::$demotedAt < $this->reprobeAfter()) {
            return;
        }
        $wasStranded = self::$staleSharedEntries;
        self::$demotedAt = null;
        self::$staleSharedEntries = false;
        self::$deadClients = [];
        self::$shared = null;
        self::$generation++;
        $this->seenGeneration = self::$generation;
        // Another process may have recovered meanwhile (cleared the down record
        // and bumped the epoch): never come back on the cached pre-outage epoch.
        self::$epochCache = [];
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete(self::CACHE_EPOCH_OPTION, 'options');
        }
        $this->recoveredOnConnect = false;
        $this->backend = $this->detectBackend();
        $this->redis = null;
        $this->memcached = null;
        $this->initializeBackend();
        self::$shared = ['backend' => $this->backend, 'redis' => $this->redis, 'memcached' => $this->memcached];
        if ($this->backend === 'transient') {
            // Still no shared backend: keep the safeguards, look again later.
            self::$staleSharedEntries = $wasStranded;
            self::$demotedAt = self::now();
        } else {
            self::$returnedOnReprobe = true;
            if ($wasStranded && !$this->recoveredOnConnect) {
                $this->recoverSharedBackend();
            }
        }
    }

    /**
     * phpredis throws for server error replies as well as for dead sockets.
     * OOM, READONLY, NOPERM, NOAUTH, WRONGTYPE ... come back as an error reply
     * from a server that is up; everything else (refused, timed out, went
     * away, broken pipe, LOADING ...) is treated as the server being down.
     */
    private static function isConnectionFailure(\Throwable $e): bool {
        $msg = $e->getMessage();
        if (preg_match('/\b(connect|connection|socket|timed? ?out|timeout|went away|refused|broken pipe|reset by peer|unreachable|network|EOF|read error|LOADING|MASTERDOWN)\b/i', $msg)) {
            return true;
        }
        return preg_match('/^\s*(-?)(OOM|READONLY|NOPERM|NOAUTH|WRONGTYPE|EXECABORT|MISCONF|NOSCRIPT|ERR)\b|\b(OOM command not allowed|READONLY You can|NOPERM|NOAUTH)/', $msg) !== 1;
    }

    /**
     * Adopt a demotion another instance made in this request, so this one does
     * not pay its own failing op (up to a read timeout) on the dead client.
     * Compares the client object, so an instance holding a different client is
     * left alone.
     */
    private function syncDemotion(): void {
        $this->reprobeIfDue();
        if ($this->seenGeneration !== self::$generation && self::$shared !== null) {
            // Another instance re-probed: take its decision.
            $this->seenGeneration = self::$generation;
            $this->backend   = self::$shared['backend'];
            $this->redis     = self::$shared['redis'];
            $this->memcached = self::$shared['memcached'];
        }
        if ($this->backend === 'transient' || !self::$deadClients) {
            return;
        }
        $client = $this->backend === 'redis' ? $this->redis : $this->memcached;
        if ($client === null || in_array($client, self::$deadClients, true)) {
            $this->backend = 'transient';
            $this->redis = null;
            $this->memcached = null;
        }
    }

    /** The key as Redis and Memcached store it: the key epoch (once a recovery set one), then storageKey(). */
    private function sharedKey(string $key): string {
        $epoch = self::epoch();
        return ($epoch !== '' ? 'e' . $epoch . '_' : '') . $this->storageKey($key);
    }

    /**
     * Initialize Memcached connection
     *
     * addServer() is lazy; getStats() is what actually connects, and a dead
     * server still answers it with a placeholder entry (pid -1), so "stats not
     * empty" never meant "server up".
     */
    private function initializeMemcached(): void {
        $target = $this->memcachedTarget();
        try {
            $factory = self::$clientFactories['memcached'] ?? null;
            $this->memcached = $factory ? $factory() : new \Memcached();

            // Connect timeout in ms; receive and send timeouts in microseconds.
            // Skipped (by name) on a build without the constant.
            $this->setMemcachedOption('OPT_CONNECT_TIMEOUT', 14, (int) round($this->connectTimeout('memcached') * 1000));
            $readMicros = (int) round($this->readTimeout('memcached') * 1000000);
            $this->setMemcachedOption('OPT_RECV_TIMEOUT', 20, $readMicros);
            $this->setMemcachedOption('OPT_SEND_TIMEOUT', 19, $readMicros);

            $this->memcached->addServer($target['host'], $target['port']);

            $alive = false;
            foreach ((array) $this->memcached->getStats() as $server) {
                if (is_array($server) && isset($server['pid']) && (int) $server['pid'] > 0) {
                    $alive = true;
                    break;
                }
            }
            if (!$alive) {
                $this->markBackend($target['id'], true);
                $this->demoteToTransient();
                return;
            }
            if ($this->hasDownRecord($target['id'])) {
                $this->recoverSharedBackend();
                $this->recoveredOnConnect = true;
            }
            $this->markBackend($target['id'], false);
        } catch (\Throwable $e) {
            $this->markBackend($target['id'], true);
            $this->demoteToTransient();
        }
    }

    private function setMemcachedOption(string $name, int $fallbackId, int $value): void {
        $const = 'Memcached::' . $name;
        $this->memcached->setOption(defined($const) ? constant($const) : $fallbackId, $value);
    }

    /**
     * Option holding the control-CSS cache generation (see cssGeneration()).
     */
    public const CSS_GENERATION_OPTION = 'wpos_css_cache_gen';

    /**
     * The key as the shared backends (Redis, Memcached) store it.
     *
     * On a multisite network every site talks to the same Redis / Memcached
     * with the same key names, so site B read site A's cached widget
     * definitions and CSS. Each site's keys carry its blog id. Transients need
     * none of this: they live in the site's own options table. A single site
     * keeps its keys exactly as they were.
     *
     * @param string $key Logical key, or a glob pattern for deletePattern()
     */
    private function storageKey(string $key): string {
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_current_blog_id')) {
            return 'b' . get_current_blog_id() . '_' . $key;
        }

        return $key;
    }

    /**
     * Generation number of the cached control CSS, part of every control-CSS
     * cache key.
     *
     * The keys are hashes of the settings, so nothing can name "this widget's
     * CSS" to delete it, and deletePattern('ewb_control_css_*') does nothing
     * on the transient backend (its glob is escaped for LIKE, so the `*` is a
     * literal) and nothing at all on Memcached. A changed widget therefore
     * kept serving its old CSS for the cache's whole hour. Bumping the
     * generation retires every entry at once, on every backend.
     */
    public static function cssGeneration(): string {
        return (string) get_option(self::CSS_GENERATION_OPTION, '0');
    }

    /**
     * Retire every cached control CSS entry (see cssGeneration()).
     */
    public static function bumpCssGeneration(): void {
        update_option(self::CSS_GENERATION_OPTION, bin2hex(random_bytes(4)));
    }

    /**
     * Option holding the data-source results cache generation (see dsGeneration()).
     */
    public const DS_GENERATION_OPTION = 'wpos_ds_cache_gen';

    /**
     * Generation number of the cached data-source results (Layer 4), part of
     * every ewb_ds_* key.
     *
     * Those keys are hashes of the query, so a saved post cannot name the
     * lists it appears in. They used to be cleared with
     * deletePattern('ewb_ds_posts_*'), which only works on Redis: Memcached
     * has no pattern delete and the transient backend escapes the glob for
     * LIKE, so the `*` is literal and nothing matched. A saved post stayed out
     * of every list for the cache's 15 minutes. Bumping the generation retires
     * every entry at once, on every backend; the old ones expire by TTL.
     */
    public static function dsGeneration(): string {
        $generation = get_option(self::DS_GENERATION_OPTION, false);
        if ($generation === false) {
            // Seed the row, autoloaded: a missing option is looked up on every
            // request that renders a list, an autoloaded one comes with the
            // options WordPress already loads.
            $generation = '0';
            add_option(self::DS_GENERATION_OPTION, $generation, '', true);
        }

        return (string) $generation;
    }

    /**
     * Retire every cached data-source result (see dsGeneration()).
     */
    public static function bumpDsGeneration(): void {
        update_option(self::DS_GENERATION_OPTION, bin2hex(random_bytes(4)), true);
    }

    /**
     * Get a value from cache
     *
     * @param string $key Cache key
     * @return mixed|null Value or null if not found
     */
    public function get(string $key) {
        $value = null;
        $this->syncDemotion();

        switch ($this->backend) {
            case 'redis':
                if (!$this->redis) { break; }
                try {
                    $value = $this->redis->get($this->sharedKey($key));
                    $value = ($value === false) ? null : maybe_unserialize($value);
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->get($key);
                }
                break;

            case 'memcached':
                if (!$this->memcached) { break; }
                try {
                    $value = $this->memcached->get($this->sharedKey($key));
                    if ($value === false) { $value = null; }
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->get($key);
                }
                break;

            case 'transient':
                $value = get_transient($key);
                if ($value === false) {
                    $value = null;
                }
                break;
        }

        if ($value !== null) {
            $this->stats['hits']++;
        } else {
            $this->stats['misses']++;
        }

        return $value;
    }

    /**
     * Set a value in cache
     *
     * @param string $key Cache key
     * @param mixed $value Value to cache
     * @param int $ttl Time to live in seconds (default: 3600)
     * @return bool Success
     */
    public function set(string $key, $value, int $ttl = 3600): bool {
        $success = false;
        $this->syncDemotion();

        switch ($this->backend) {
            case 'redis':
                if (!$this->redis) { break; }
                try {
                    $success = (bool) $this->redis->setex($this->sharedKey($key), $ttl, maybe_serialize($value));
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->set($key, $value, $ttl);
                }
                break;

            case 'memcached':
                if (!$this->memcached) { break; }
                try {
                    $success = (bool) $this->memcached->set($this->sharedKey($key), $value, $ttl);
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->set($key, $value, $ttl);
                }
                break;

            case 'transient':
                $success = set_transient($key, $value, $ttl);
                break;
        }

        if ($success) {
            $this->stats['sets']++;
        }

        return $success;
    }

    /**
     * Delete a value from cache
     *
     * @param string $key Cache key
     * @return bool Success
     */
    public function delete(string $key): bool {
        $success = false;
        $this->syncDemotion();

        switch ($this->backend) {
            case 'redis':
                if (!$this->redis) { break; }
                try {
                    $success = $this->redis->del($this->sharedKey($key)) > 0;
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->delete($key);
                }
                break;

            case 'memcached':
                if (!$this->memcached) { break; }
                try {
                    $success = (bool) $this->memcached->delete($this->sharedKey($key));
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->delete($key);
                }
                break;

            case 'transient':
                $this->retireSharedEntriesIfStranded();
                $success = delete_transient($key);
                break;
        }

        if ($success) {
            $this->stats['deletes']++;
        }

        return $success;
    }

    /**
     * Delete multiple keys matching a pattern
     *
     * @param string $pattern Key pattern (e.g., 'ewb_widget_*')
     * @return int Number of keys deleted
     */
    public function deletePattern(string $pattern): int {
        $count = 0;
        $this->syncDemotion();

        switch ($this->backend) {
            case 'redis':
                if (!$this->redis) { break; }
                try {
                    $keys = $this->redis->keys($this->sharedKey($pattern));
                    if (!empty($keys)) {
                        $count = $this->redis->del($keys);
                    }
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->deletePattern($pattern);
                }
                break;

            case 'memcached':
                // Memcached doesn't support pattern deletion
                // Would need to track keys separately
                break;

            case 'transient':
                // Delete transients matching pattern
                $this->retireSharedEntriesIfStranded();
                global $wpdb;
                $sql = $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like('_transient_' . $pattern) . '%'
                );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
                $count = $wpdb->query($sql);

                // Also delete timeout options
                $sql = $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like('_transient_timeout_' . $pattern) . '%'
                );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
                $wpdb->query($sql);
                break;
        }

        $this->stats['deletes'] += $count;
        return $count;
    }

    /**
     * Flush all cache
     *
     * WARNING: This will clear ALL cache in the backend, not just EWB cache
     *
     * @return bool Success
     */
    public function flush(): bool {
        $this->syncDemotion();
        switch ($this->backend) {
            case 'redis':
                if (!$this->redis) { break; }
                try {
                    return (bool) $this->redis->flushDB();
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->flush();
                }

            case 'memcached':
                if (!$this->memcached) { break; }
                try {
                    return (bool) $this->memcached->flush();
                } catch (\Throwable $e) {
                    $this->runtimeFailure($e);
                    return $this->flush();
                }

            case 'transient':
                // Delete this cache's transients, not every ewb_ one (the
                // RateLimiter's counters are transients too).
                $this->retireSharedEntriesIfStranded();
                $this->deleteCacheTransients();
                return true;
        }

        return false;
    }

    /**
     * Drop every entry of this cache's key families, on every backend, and
     * nothing else (the RateLimiter's ewb_ratelimit_* and the ewb_api_*
     * transients are not this cache).
     *
     * Redis and Memcached: a new key epoch, which makes all of it unreachable
     * at once without a KEYS/SCAN and without depending on how the client
     * prefixes keys. Transients: the family-scoped delete. Used by
     * CacheInvalidation::clearAllCache() instead of deletePattern('ewb_*'),
     * which on the transient backend is a LIKE on a literal asterisk and so
     * cleared nothing, and on Redis would match more than this cache.
     */
    public function clearCacheFamilies(): void {
        // Always sync: an instance built while degraded may be outdated after
        // another instance re-probed back to the shared backend.
        // (An instance built without its constructor has no backend at all.)
        if (isset($this->backend)) {
            $this->syncDemotion();
        }
        $backend = $this->backend ?? 'transient';
        if ($backend === 'redis' || $backend === 'memcached' || self::$staleSharedEntries) {
            self::bumpEpoch();
        }
        $this->deleteCacheTransients();
    }

    /**
     * Get cache statistics
     *
     * @return array Statistics
     */
    public function getStats(): array {
        $this->syncDemotion();
        $hitRate = $this->stats['hits'] + $this->stats['misses'] > 0
            ? round(($this->stats['hits'] / ($this->stats['hits'] + $this->stats['misses'])) * 100, 2)
            : 0;

        return [
            'backend' => $this->backend,
            'hits' => $this->stats['hits'],
            'misses' => $this->stats['misses'],
            'sets' => $this->stats['sets'],
            'deletes' => $this->stats['deletes'],
            'hit_rate' => $hitRate . '%',
        ];
    }

    /**
     * Get the current backend type
     *
     * @return string Backend type
     */
    public function getBackend(): string {
        $this->syncDemotion();
        return $this->backend;
    }

    /**
     * Check if cache is available (not transient)
     *
     * @return bool True if using Redis or Memcached
     */
    public function isPersistentCache(): bool {
        $this->syncDemotion();
        return in_array($this->backend, ['redis', 'memcached']);
    }
}
