<?php
/**
 * Per-document mutex (04 §8), held from reading the source to finishing the
 * save. Name: wpos_el_ + first 12 hex of md5( $wpdb->prefix . get_current_blog_id() )
 * + _ + post id. MySQL/MariaDB GET_LOCK( name, 5 ); otherwise an add_option
 * lock with a 30-second expiry. Not acquired in 5 seconds: el_busy (409).
 *
 * The backends (GET_LOCK, the INSERT IGNORE option lock) and the in-process
 * re-entrancy live in the shared core (WPOS\Engine\Concurrency\Mutex);
 * this class configures it with the wpos_el_ lock prefix and Elementor's
 * error class.
 *
 * @package WPOS\ElementorEngine\Concurrency
 */

namespace WPOS\ElementorEngine\Concurrency;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\EngineError;

final class Mutex extends \WPOS\Engine\Concurrency\Mutex
{
    /** Lock-name prefix of the Elementor engine (04 §8). */
    public const LOCK_PREFIX = 'wpos_el_';

    /**
     * @param string|null $backend self::BACKEND_*; null detects (option on SQLite, else GET_LOCK)
     * @param object|null $db wpdb-like (prefix, options, prepare, get_var, query, suppress_errors)
     * @param callable|null $now clock in seconds (float)
     * @param callable|null $sleep sleeps the given microseconds
     */
    public function __construct(?string $backend = null, ?object $db = null, ?callable $now = null, ?callable $sleep = null)
    {
        parent::__construct(self::LOCK_PREFIX, EngineError::class, $backend, $db, $now, $sleep);
    }

    /**
     * The lock name from its parts: wpos_el_ + md5(prefix . blog id)[0..12] + _ + post id.
     * At most 41 characters, inside MySQL's 64-character limit for GET_LOCK names.
     */
    public static function lockName(string $tablePrefix, int $blogId, int $postId): string
    {
        return self::lockNameFor(self::LOCK_PREFIX, $tablePrefix, $blogId, $postId);
    }
}
