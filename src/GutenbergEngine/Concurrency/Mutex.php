<?php
/**
 * The per-document write mutex of the Gutenberg engine (04 §11), the shared
 * core's Mutex with lock prefix wpos_gb_ and the gb error class (gb_busy).
 *
 * Keyed by one integer post id per document (04 §11.1). A theme-file
 * template with no post yet takes key 0 while its override draft is created
 * (04 §11.2); the shared Mutex accepts 0. The wpos_gb_ and wpos_el_ mutexes
 * do not exclude each other; gb_* writes refuse Elementor documents before
 * any lock instead (04 §11.4).
 *
 * @package WPOS\GutenbergEngine\Concurrency
 */

namespace WPOS\GutenbergEngine\Concurrency;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;

final class Mutex extends \WPOS\Engine\Concurrency\Mutex
{
    /** Lock-name prefix of the Gutenberg engine. */
    public const LOCK_PREFIX = 'wpos_gb_';

    /** The reserved key of a document that has no post yet (04 §11.2). */
    public const NO_POST = 0;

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

    /** wpos_gb_ + md5(table prefix . blog id)[0..12] + _ + post id. */
    public static function lockName(string $tablePrefix, int $blogId, int $postId): string
    {
        return self::lockNameFor(self::LOCK_PREFIX, $tablePrefix, $blogId, $postId);
    }
}
