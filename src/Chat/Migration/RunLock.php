<?php
/**
 * The one-runner lock, and why it is no longer a file with a timestamp in it.
 *
 * A second runner starting while the first is still working is the single most
 * destructive thing that can happen to a clone: both write the same shadow
 * tables, both advance their own copy of the cursor, and whichever saves the
 * job last wins — with rows the other one wrote counted twice or not at all.
 *
 * THE OLD LOCK LET THAT HAPPEN IN THREE WAYS, and every one of them was a
 * moment the lock file was EMPTY or looked old:
 *
 *   1. `fopen(..., 'x')` creates the file and `fwrite` fills it a moment
 *      later. A second request reading in between read '', cast it to 0,
 *      judged a lock "held since 1970" stale, deleted it and took the run.
 *   2. The heartbeat was `file_put_contents(..., LOCK_EX)`, which TRUNCATES
 *      before it takes the lock and writes. Same empty read, same outcome, on
 *      every step of every run.
 *   3. The heartbeat only ran between steps, and one step can legitimately be
 *      three 180-second relay attempts. The stale threshold was 600 seconds;
 *      a slow batch on a slow link crossed it while the runner was alive and
 *      working, and the next browser kick started a second one.
 *
 * WHAT HOLDS NOW is `flock()` on a file that is never deleted and never
 * renamed. The kernel owns the lock, not a timestamp: a runner that is alive
 * holds it, full stop, however long its step takes, and a runner that dies —
 * a fatal, a killed worker, a host recycling the process — releases it the
 * instant its file descriptor closes. There is nothing to judge stale, so
 * there is nothing to judge wrongly.
 *
 * The file is never unlinked because unlinking a flock target is how two
 * holders happen: a waiter that opened the OLD inode locks it after the
 * holder deletes it, while a third request creates a NEW file at the same path
 * and locks that. Both "hold the lock".
 *
 * THE FALLBACK, for a filesystem that answers `flock()` with an error rather
 * than a lock (some network mounts do). There the old scheme is the only one
 * available, with its two empty-read holes closed: the payload is never
 * truncated (the heartbeat `touch`es the file instead of rewriting it), and an
 * unreadable payload falls back to the file's own mtime instead of to zero.
 * The remaining race — two requests breaking the same stale lock in the same
 * millisecond — is the one this scheme cannot close, and it now needs a lock
 * that has genuinely been silent for longer than any step can take.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class RunLock {

    /** The handle holding the kernel lock, for as long as this request runs. */
    private static $handle = null;

    /** Which scheme this request's claim used: 'flock', 'file' or ''. */
    private static $mode = '';

    /**
     * Take the lock, without waiting.
     *
     * @param int $staleSeconds used by the fallback only — see the class note.
     */
    public static function claim(string $path, int $staleSeconds): bool {
        if (self::$handle !== null || self::$mode === 'file') {
            /* Already ours. Asking twice in one request is a caller bug, not a
               second runner, and refusing it would stop the job for nothing. */
            return true;
        }

        $handle = @fopen($path, 'c+'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        if ($handle !== false) {
            $wouldBlock = 0;
            if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                /* The payload is for a human reading the directory; nothing
                   decides anything from it in this mode. Written after the
                   lock is held, so it can be truncated safely. */
                @ftruncate($handle, 0);
                @fwrite($handle, self::payload()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
                @fflush($handle);
                self::$handle = $handle;
                self::$mode   = 'flock';
                return true;
            }
            @fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API

            /* Held by somebody else. */
            if ($wouldBlock) {
                return false;
            }
            /* A failure that is not "would block" is a filesystem without
               advisory locks. Only then does the fallback run — but it MUST
               NOT run while a live flock holder exists on a filesystem that
               does support them, which is what the would-block test above
               establishes. */
            if (self::heldByKernel($path)) {
                return false;
            }
        }

        return self::claimByFile($path, $staleSeconds);
    }

    /** Say the runner is alive. Only the fallback needs it; the kernel lock does not age. */
    public static function heartbeat(string $path): void {
        if (self::$mode === 'file') {
            /* touch(), never a rewrite: a rewrite truncates first, and an empty
               read is exactly what the old lock mistook for a dead one. */
            @touch($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
            clearstatcache(true, $path);
        }
    }

    /** Let go. The flock file stays where it is — see the class note. */
    public static function release(string $path): void {
        if (self::$handle !== null) {
            @flock(self::$handle, LOCK_UN);
            @fclose(self::$handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
            self::$handle = null;
        } elseif (self::$mode === 'file') {
            wp_delete_file($path);
        }
        self::$mode = '';
    }

    /**
     * Is a live runner holding it right now?
     *
     * Answered by TRYING the kernel lock, which is the only question with a
     * true answer: a record that says "running" can be one a dead process left
     * behind, and a record that has not been written for ten minutes can be a
     * runner in the middle of one very slow download.
     */
    public static function isHeld(string $path, int $staleSeconds): bool {
        if (self::$handle !== null || self::$mode === 'file') {
            return true;
        }
        if (!is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'c+'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        if ($handle === false) {
            return false;
        }
        $wouldBlock = 0;
        if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            /* Nobody holds it — and the kernel just proved it supports the
               lock, so the fallback is not the scheme in use here and the
               payload a released runner left behind means nothing. */
            @flock($handle, LOCK_UN);
            @fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
            return false;
        }
        @fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        if ($wouldBlock) {
            return true;
        }
        /* No advisory locks on this filesystem: the fallback's rule. */
        return self::fileLockIsLive($path, $staleSeconds);
    }

    /**
     * Is a fallback lock with this payload and this mtime old enough to break?
     *
     * Pure, so the rule can be tested without a filesystem. The payload's own
     * time is preferred; an EMPTY or unreadable payload — a file caught
     * between creation and its first write — falls back to the mtime, and a
     * file with neither is judged live, never "held since 1970".
     */
    public static function isStale(string $payload, int $mtime, int $now, int $staleSeconds): bool {
        $held = 0;
        if (preg_match('/^(\d{9,})/', trim($payload), $m)) {
            $held = (int) $m[1];
        }
        /* The later of the two: the heartbeat moves the mtime and leaves the
           payload where the claim wrote it. */
        $held = max($held, $mtime);
        if ($held <= 0) {
            return false;
        }
        return ($now - $held) >= $staleSeconds;
    }

    /* ----------------------------------------------------------- fallback */

    private static function claimByFile(string $path, int $staleSeconds): bool {
        $handle = @fopen($path, 'x'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        if ($handle !== false) {
            @fwrite($handle, self::payload()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
            @fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
            self::$mode = 'file';
            return true;
        }

        if (self::fileLockIsLive($path, $staleSeconds)) {
            return false;
        }

        wp_delete_file($path);
        $handle = @fopen($path, 'x'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        if ($handle === false) {
            return false;
        }
        @fwrite($handle, self::payload()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        @fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        self::$mode = 'file';
        return true;
    }

    private static function fileLockIsLive(string $path, int $staleSeconds): bool {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return false;
        }
        $payload = (string) @file_get_contents($path);
        $mtime   = (int) @filemtime($path);
        return !self::isStale($payload, $mtime, time(), $staleSeconds);
    }

    /** Would the kernel refuse a lock on this file right now? */
    private static function heldByKernel(string $path): bool {
        $handle = @fopen($path, 'r'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        if ($handle === false) {
            return false;
        }
        $wouldBlock = 0;
        $got = @flock($handle, LOCK_SH | LOCK_NB, $wouldBlock);
        if ($got) {
            @flock($handle, LOCK_UN);
        }
        @fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        return !$got && (bool) $wouldBlock;
    }

    private static function payload(): string {
        return time() . ' ' . (function_exists('getmypid') ? (int) getmypid() : 0);
    }

    /** Tests only: forget this request's claim without touching the disk. */
    public static function forgetForTests(): void {
        if (self::$handle !== null) {
            @flock(self::$handle, LOCK_UN);
            @fclose(self::$handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flock() run lock needs a real file handle; WP_Filesystem has no locking API
        }
        self::$handle = null;
        self::$mode   = '';
    }
}
