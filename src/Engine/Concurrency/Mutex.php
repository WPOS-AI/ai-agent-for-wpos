<?php
/**
 * Per-document mutex (spec/elementor-engine 04 §8), held from reading the
 * source to finishing the save. Shared by the engines; each gives its lock
 * prefix (Elementor "wpos_el_") and its error class.
 *
 * Name: <lock prefix> + first 12 hex of md5( $wpdb->prefix . get_current_blog_id() )
 * + _ + post id. MySQL/MariaDB GET_LOCK( name, 5 ); otherwise an add_option
 * lock with a 30-second expiry. Not acquired in 5 seconds: <prefix>busy (409).
 *
 * Backends:
 *  - get_lock: SELECT GET_LOCK(name, 5) / RELEASE_LOCK(name). GET_LOCK answers
 *    1 (acquired), 0 (timed out: <prefix>busy) or NULL (error: the call falls
 *    back to the option lock, as on a database without named locks).
 *  - option: one row in the options table named after the lock, value
 *    "<expiry unix time>:<owner token>". It is added with INSERT IGNORE, the
 *    atomic form of add_option (add_option itself checks, then upserts with
 *    ON DUPLICATE KEY UPDATE, so two callers could both "add"; WordPress's own
 *    option lock, WP_Upgrader::create_lock in
 *    wp-admin/includes/class-wp-upgrader.php, uses INSERT IGNORE for the same
 *    reason). A row past its expiry is taken over; release deletes only the
 *    row this call wrote.
 *
 * The mutex is re-entrant inside one PHP process: a nested withLock() on a
 * document this process already holds runs at once (the option lock would
 * otherwise wait 5 seconds on itself). Engines with different prefixes never
 * share a lock.
 *
 * @package WPOS\Engine\Concurrency
 */

namespace WPOS\Engine\Concurrency;

defined('ABSPATH') || exit;

use WPOS\Engine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data (or programmer errors), never printed as HTML.

class Mutex
{
    public const WAIT_SECONDS = 5;
    public const OPTION_EXPIRY_SECONDS = 30;

    public const BACKEND_GET_LOCK = 'get_lock';
    public const BACKEND_OPTION = 'option';

    /** Poll interval of the option lock, in microseconds. */
    public const POLL_MICROSECONDS = 100000;

    /** Longest lock prefix: the name stays inside MySQL's 64-character GET_LOCK limit. */
    public const MAX_PREFIX_LENGTH = 24;

    /** @var array<string,int> lock name => nesting depth held by this process */
    private static array $held = [];

    private string $lockPrefix;

    /** @var class-string<EngineError> */
    private string $errorClass;

    private ?string $backend;

    /** @var object|null a wpdb-like object; null = the global $wpdb at call time */
    private ?object $db;

    /** @var callable(): float */
    private $now;

    /** @var callable(int): void */
    private $sleep;

    /**
     * @param string $lockPrefix the engine's lock prefix, e.g. "wpos_el_" ([a-z0-9_], at most MAX_PREFIX_LENGTH)
     * @param class-string<EngineError> $errorClass the engine's error class (<prefix>busy, <prefix>internal)
     * @param string|null $backend self::BACKEND_*; null detects (option on SQLite, else GET_LOCK)
     * @param object|null $db wpdb-like (prefix, options, prepare, get_var, query, suppress_errors)
     * @param callable|null $now clock in seconds (float)
     * @param callable|null $sleep sleeps the given microseconds
     */
    public function __construct(string $lockPrefix, string $errorClass, ?string $backend = null, ?object $db = null, ?callable $now = null, ?callable $sleep = null)
    {
        self::assertPrefix($lockPrefix);
        $this->lockPrefix = $lockPrefix;
        $this->errorClass = EngineError::assertClass($errorClass);
        if ($backend !== null && $backend !== self::BACKEND_GET_LOCK && $backend !== self::BACKEND_OPTION) {
            throw new \InvalidArgumentException('unknown mutex backend: ' . $backend);
        }
        $this->backend = $backend;
        $this->db = $db;
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (int $us): void {
            usleep($us);
        };
    }

    /** The lock prefix (e.g. "wpos_el_"). */
    public function lockPrefix(): string
    {
        return $this->lockPrefix;
    }

    /** The lock name for $postId (04 §8). */
    public function name(int $postId): string
    {
        $db = $this->db();
        $prefix = isset($db->prefix) ? (string) $db->prefix : '';
        $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;

        return self::lockNameFor($this->lockPrefix, $prefix, $blogId, $postId);
    }

    /**
     * The lock name from its parts: lock prefix + md5(table prefix . blog id)[0..12] + _ + post id.
     * At most MAX_PREFIX_LENGTH + 33 characters, inside MySQL's 64-character limit for GET_LOCK names.
     */
    public static function lockNameFor(string $lockPrefix, string $tablePrefix, int $blogId, int $postId): string
    {
        return $lockPrefix . substr(md5($tablePrefix . $blogId), 0, 12) . '_' . $postId;
    }

    /** A lock prefix is [a-z0-9_], non-empty and at most MAX_PREFIX_LENGTH long. */
    public static function assertPrefix(string $lockPrefix): void
    {
        if (preg_match('/^[a-z0-9_]{1,' . self::MAX_PREFIX_LENGTH . '}$/', $lockPrefix) !== 1) {
            throw new \InvalidArgumentException('bad mutex lock prefix: ' . $lockPrefix);
        }
    }

    /**
     * Run $fn holding the document's mutex; always released.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws EngineError <prefix>busy
     *
     * @see spec/elementor-engine/04-lifecycle.md §8
     */
    public function withLock(int $postId, callable $fn)
    {
        $name = $this->name($postId);

        if (isset(self::$held[$name])) {
            self::$held[$name]++;
            try {
                return $fn();
            } finally {
                self::$held[$name]--;
            }
        }

        $release = $this->acquire($name, $postId);
        self::$held[$name] = 1;
        try {
            return $fn();
        } finally {
            unset(self::$held[$name]);
            try {
                $release();
            } catch (\Throwable $e) {
                // A failed release must not mask $fn's own result or error: a named lock
                // ends with the connection, an option lock expires after 30 s.
            }
        }
    }

    /**
     * The backend this instance tries first: the forced one, or option on
     * SQLite (the SQLite Database Integration plugin's wp-content/db.php
     * defines DB_ENGINE 'sqlite'), else get_lock.
     */
    public function backend(): string
    {
        if ($this->backend !== null) {
            return $this->backend;
        }
        if (defined('DB_ENGINE') && strtolower((string) constant('DB_ENGINE')) === 'sqlite') {
            return self::BACKEND_OPTION;
        }

        return self::BACKEND_GET_LOCK;
    }

    /**
     * Whether an option-lock value is past its expiry. A value that does not
     * parse counts as expired (nothing this class writes looks like that).
     */
    public static function optionExpired(string $value, float $now): bool
    {
        $expiry = strstr($value, ':', true);
        if ($expiry === false || $expiry === '' || !ctype_digit($expiry)) {
            return true;
        }

        return (int) $expiry <= $now;
    }

    /**
     * Take the lock or throw <prefix>busy.
     *
     * @return callable(): void the release
     */
    private function acquire(string $name, int $postId): callable
    {
        if ($this->backend() === self::BACKEND_GET_LOCK) {
            $got = $this->getLock($name);
            if ($got === true) {
                return function () use ($name): void {
                    $this->releaseLock($name);
                };
            }
            if ($got === false) {
                throw $this->busy($postId);
            }
            // null: the server has no usable named locks; use the option lock.
        }

        return $this->acquireOption($name, $postId);
    }

    /** true acquired, false timed out, null not available (error or NULL answer). */
    private function getLock(string $name): ?bool
    {
        $db = $this->db();
        $quiet = method_exists($db, 'suppress_errors') ? $db->suppress_errors(true) : null;
        try {
            $answer = $db->get_var($db->prepare('SELECT GET_LOCK(%s, %d)', $name, self::WAIT_SECONDS));
        } catch (\Throwable $e) {
            $answer = null;
        } finally {
            if ($quiet !== null) {
                $db->suppress_errors($quiet);
            }
        }
        if ($answer === null || $answer === '') {
            return null;
        }

        return (string) $answer === '1';
    }

    private function releaseLock(string $name): void
    {
        $db = $this->db();
        $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    /** @return callable(): void */
    private function acquireOption(string $name, int $postId): callable
    {
        $deadline = ($this->now)() + self::WAIT_SECONDS;
        $token = bin2hex(random_bytes(8));

        while (true) {
            $now = ($this->now)();
            $value = (int) ceil($now + self::OPTION_EXPIRY_SECONDS) . ':' . $token;
            if ($this->optionInsert($name, $value)) {
                return function () use ($name, $value): void {
                    $this->optionDelete($name, $value);
                };
            }
            $current = $this->optionRead($name);
            if ($current !== null && self::optionExpired($current, $now)) {
                // An expired holder: remove exactly that row, then try again at once.
                $this->optionDelete($name, $current);
                continue;
            }
            if (($this->now)() >= $deadline) {
                throw $this->busy($postId);
            }
            ($this->sleep)(self::POLL_MICROSECONDS);
        }
    }

    private function optionInsert(string $name, string $value): bool
    {
        $db = $this->db();
        $quiet = method_exists($db, 'suppress_errors') ? $db->suppress_errors(true) : null;
        try {
            $result = $db->query($db->prepare(
                "INSERT IGNORE INTO `{$db->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'off') /* LOCK */",
                $name,
                $value
            ));
        } finally {
            if ($quiet !== null) {
                $db->suppress_errors($quiet);
            }
        }
        $this->forgetCached($name);

        return $result !== false && (int) $result === 1;
    }

    private function optionRead(string $name): ?string
    {
        $db = $this->db();
        $v = $db->get_var($db->prepare("SELECT `option_value` FROM `{$db->options}` WHERE `option_name` = %s", $name));

        return $v === null ? null : (string) $v;
    }

    /** Delete the row only while it still holds $value (never a successor's lock). */
    private function optionDelete(string $name, string $value): void
    {
        $db = $this->db();
        $db->query($db->prepare(
            "DELETE FROM `{$db->options}` WHERE `option_name` = %s AND `option_value` = %s",
            $name,
            $value
        ));
        $this->forgetCached($name);
    }

    /** Keep the options cache from serving a lock row this class changed behind it. */
    private function forgetCached(string $name): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($name, 'options');
        }
    }

    private function db(): object
    {
        if ($this->db !== null) {
            return $this->db;
        }
        global $wpdb;
        if (!is_object($wpdb)) {
            $errorClass = $this->errorClass;
            throw $errorClass::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'no database connection']);
        }

        return $wpdb;
    }

    private function busy(int $postId): EngineError
    {
        return ($this->errorClass)::ofRole(EngineError::ROLE_BUSY, ['post_id' => $postId]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
