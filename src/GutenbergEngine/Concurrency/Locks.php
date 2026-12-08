<?php
/**
 * Post locks and editor sessions for gb_* writes (wp_check_post_lock through
 * Engine\Concurrency\PostLocks; gb_locked) (04 §9).
 *
 * - The lock read is the integer post of 04 §11.1 (DocumentRef::lockKey()): the main post of a post,
 *   pattern or navigation document, the stored template post (published override or the engine's
 *   override draft). A theme-file template with no post has no lock.
 * - Another user's fresh `_edit_lock` (wp_check_post_lock, wp-admin/includes/post.php, inside
 *   wp_check_post_lock_window) refuses with gb_locked {doc, who, user_id, reason: "post_lock", post_id};
 *   `who` is the display name, else user_login, else "user #<id>" (PostLocks::who). The acting user's own
 *   lock never refuses. `force` overrides.
 * - The engine never takes or clears a post lock (writes are short).
 * - The per-document mutex (Concurrency\Mutex, gb_busy after 5 s) is taken by the writer around the
 *   whole write, after this check (04 §11.3).
 *
 * Owner: GB-LOCKS. Spec: 04 §9, §11.
 *
 * @package WPOS\GutenbergEngine\Concurrency
 */

namespace WPOS\GutenbergEngine\Concurrency;

defined('ABSPATH') || exit;

use WPOS\Engine\Concurrency\PostLocks;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Locks
{
    public function __construct(private readonly PostLocks $locks = new PostLocks())
    {
    }

    /**
     * Refuse with gb_locked when another user holds the post lock of $doc (main post or override); $force
     * overrides.
     */
    public function check(DocumentRef $doc, bool $force): void
    {
        if ($force) {
            return;
        }
        $postId = $doc->lockKey();
        if ($postId <= Mutex::NO_POST) {
            return;
        }
        $holder = $this->locks->lockedBy($postId);
        if ($holder === null) {
            return;
        }
        $e = $this->locks->lockedError(EngineError::class, $postId, $holder, PostLocks::REASON_POST_LOCK);
        throw new EngineError($e->errorCode(), ['doc' => $doc->doc] + $e->data());
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
