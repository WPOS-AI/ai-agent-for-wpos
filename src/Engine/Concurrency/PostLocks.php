<?php
/**
 * The WordPress post lock as the engines read it (spec/elementor-engine
 * 04 §7), shared by the engines: who else holds wp_check_post_lock, whether
 * the acting account itself holds a fresh "_edit_lock", and the
 * <prefix>locked error both build from it.
 *
 * Builder-specific editor state (Elementor's unsaved-changes transient) stays
 * in the engine's own subclass. The engines never take or clear a lock
 * themselves: this class only reads them.
 *
 * @package WPOS\Engine\Concurrency
 */

namespace WPOS\Engine\Concurrency;

defined('ABSPATH') || exit;

use WPOS\Engine\EngineError;

class PostLocks
{
    public const REASON_POST_LOCK = 'post_lock';
    /** The acting user's OWN editor session, refused only when agents share that account. */
    public const REASON_SHARED_ACCOUNT = 'shared_account';

    /** WordPress's default wp_check_post_lock_window (wp-admin/includes/post.php), in seconds. */
    private const DEFAULT_LOCK_WINDOW = 150;

    /** @var callable(int): (int|false) wp_check_post_lock semantics */
    private $postLock;

    /** @var callable(): int get_current_user_id */
    private $currentUser;

    /** @var callable(int): ?string display name of a user id, null when unknown */
    private $displayName;

    /** @var callable(int): mixed the raw "_edit_lock" post meta ("<time>:<user id>") */
    private $editLock;

    /** @var callable(): int the current Unix time */
    private $now;

    /** @var callable(): int seconds a post lock stays fresh (wp_check_post_lock_window) */
    private $lockWindow;

    /**
     * Every collaborator defaults to WordPress; unit tests pass their own.
     */
    public function __construct(
        ?callable $postLock = null,
        ?callable $currentUser = null,
        ?callable $displayName = null,
        ?callable $editLock = null,
        ?callable $now = null,
        ?callable $lockWindow = null
    ) {
        $this->postLock = $postLock ?? static function (int $postId) {
            if (!function_exists('wp_check_post_lock') && defined('ABSPATH')) {
                // wp_check_post_lock lives in wp-admin/includes/post.php, which REST and
                // MCP requests do not load.
                require_once ABSPATH . 'wp-admin/includes/post.php';
            }
            return function_exists('wp_check_post_lock') ? wp_check_post_lock($postId) : false;
        };
        $this->currentUser = $currentUser ?? static fn (): int => (int) get_current_user_id();
        $this->displayName = $displayName ?? static function (int $userId): ?string {
            $user = function_exists('get_userdata') ? get_userdata($userId) : false;
            if (!is_object($user)) {
                return null;
            }
            $name = (string) ($user->display_name ?? '');
            return $name !== '' ? $name : (string) ($user->user_login ?? '');
        };
        $this->editLock = $editLock ?? static fn (int $postId) => get_post_meta($postId, '_edit_lock', true);
        $this->now = $now ?? static fn (): int => time();
        $this->lockWindow = $lockWindow ?? static fn (): int => (int) apply_filters('wp_check_post_lock_window', self::DEFAULT_LOCK_WINDOW);
    }

    /** User id holding the WordPress post lock, other than the acting user; null when none. */
    public function lockedBy(int $postId): ?int
    {
        if ($postId <= 0) {
            return null;
        }
        // WP wp-admin/includes/post.php wp_check_post_lock(): the _edit_lock holder when the
        // lock is inside wp_check_post_lock_window (150 s) and is not the current user; false otherwise.
        $user = ($this->postLock)($postId);

        return self::otherUser($user, ($this->currentUser)());
    }

    /**
     * Is the WordPress post lock on $postId held by $userId and still fresh?
     * (wp_check_post_lock ignores the current user; this does not.)
     */
    public function heldBy(int $postId, int $userId): bool
    {
        // wp-admin/includes/post.php wp_check_post_lock(): "_edit_lock" is "<time>:<user id>",
        // fresh while time > now - wp_check_post_lock_window.
        $raw = ($this->editLock)($postId);
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $parts = explode(':', $raw);
        $time = (int) ($parts[0] ?? 0);
        $user = (int) ($parts[1] ?? 0);

        return $user === $userId && $time > (($this->now)() - ($this->lockWindow)());
    }

    /** The acting user id. */
    public function currentUser(): int
    {
        return (int) ($this->currentUser)();
    }

    /** A user's display name (login when it has none), null when unknown. */
    public function displayName(int $userId): ?string
    {
        return ($this->displayName)($userId);
    }

    /**
     * The <prefix>locked error of an engine: data {post_id, who, user_id, reason}.
     *
     * @param class-string<EngineError> $errorClass
     */
    public function lockedError(string $errorClass, int $postId, int $holder, string $reason, ?string $message = null): EngineError
    {
        return EngineError::assertClass($errorClass)::ofRole(EngineError::ROLE_LOCKED, [
            'post_id' => $postId,
            'who' => self::who($holder, $this->displayName($holder)),
            'user_id' => $holder,
            'reason' => $reason,
        ], $message);
    }

    /**
     * A positive user id other than $actingUser, or null. Values that are not
     * a positive integer (false, '', 0, junk) name nobody.
     *
     * @param mixed $value
     */
    public static function otherUser($value, int $actingUser): ?int
    {
        if (is_int($value)) {
            $id = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $id = (int) $value;
        } else {
            return null;
        }

        return $id > 0 && $id !== $actingUser ? $id : null;
    }

    /** The {who} of <prefix>locked: the user's display name, or "user #<id>" when it has none. */
    public static function who(int $userId, ?string $displayName): string
    {
        $name = $displayName !== null ? trim($displayName) : '';

        return $name !== '' ? $name : 'user #' . $userId;
    }
}
