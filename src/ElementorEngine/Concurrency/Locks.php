<?php
/**
 * Post locks and other users' unsaved editor work (04 §7). The V3 writer,
 * publish and discard refuse with el_locked when another user holds the
 * WordPress post lock (wp_check_post_lock) or the transient
 * _elementor_editor_unsaved_{post_id} holds another user's id; force
 * overrides. The V4 abilities use Elementor's own guard (not this class).
 *
 * The engine never takes or clears either lock itself (04 §7): this class
 * only reads them.
 *
 * The WordPress post-lock half (lockedBy, the acting account's own fresh
 * _edit_lock, otherUser, who, REASON_POST_LOCK, REASON_SHARED_ACCOUNT) is the
 * shared core's (WPOS\Engine\Concurrency\PostLocks); Elementor's
 * unsaved-editor transient and the el_locked refusals are this class's.
 *
 * @package WPOS\ElementorEngine\Concurrency
 */

namespace WPOS\ElementorEngine\Concurrency;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;
use WPOS\Engine\Concurrency\PostLocks;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Locks extends PostLocks
{
    public const REASON_EDITOR_UNSAVED = 'editor_unsaved';

    /** @var callable(string): mixed get_transient */
    private $transient;

    /**
     * Every collaborator defaults to WordPress; unit tests pass their own.
     */
    public function __construct(
        ?callable $postLock = null,
        ?callable $transient = null,
        ?callable $currentUser = null,
        ?callable $displayName = null,
        ?callable $editLock = null,
        ?callable $now = null,
        ?callable $lockWindow = null
    ) {
        parent::__construct($postLock, $currentUser, $displayName, $editLock, $now, $lockWindow);
        $this->transient = $transient ?? static fn (string $key) => get_transient($key);
    }

    /**
     * Refuse when $userId ITSELF has the document open in the editor: a fresh
     * WordPress post lock held by $userId, or Elementor's unsaved-changes
     * marker naming $userId.
     *
     * check() never sees these, by design: wp_check_post_lock() and Elementor's
     * own guard both ignore the current user, because a person is never locked
     * out by their own tab. That design breaks when agents run under an
     * account a person also uses. The site MCP's backend key has no per-user
     * identity and acts as the run-as administrator (RestBridge::runUserId,
     * usually the site owner): an agent write would then pass every lock check
     * while the owner has the page open, and land in the same autosave the
     * owner's editor keeps saving, so one side silently overwrites the other.
     * The engine never takes or clears either lock itself (04 §7), so a fresh
     * lock or marker under this account is a person's editor session.
     *
     * A minted site-MCP token has the same problem in a milder form: it acts as
     * the person who minted it, who may have the page open themselves.
     *
     * Only the site MCP door uses this (ElementorEngineTools::call). force overrides it.
     *
     * @throws EngineError el_locked (reason shared_account)
     */
    public function checkOwnSession(int $postId, int $userId, bool $force): void
    {
        if ($force || $postId <= 0 || $userId <= 0) {
            return;
        }
        $held = $this->heldBy($postId, $userId) || self::otherUser(($this->transient)(self::unsavedKey($postId)), 0) === $userId;
        if (!$held) {
            return;
        }
        $who = self::who($userId, $this->displayName($userId));

        throw new EngineError(ErrorCodes::EL_LOCKED, [
            'post_id' => $postId,
            'who' => $who,
            'user_id' => $userId,
            'reason' => self::REASON_SHARED_ACCOUNT,
        ], sprintf(
            'Document %d is open in the Elementor editor as %s, the same WordPress account this agent acts as; an agent edit now would overwrite that editor session (or be overwritten by it).',
            $postId,
            $who
        ));
    }

    /**
     * @throws EngineError el_locked (data: post_id, who, user_id, reason)
     *
     * @see spec/elementor-engine/04-lifecycle.md §7
     */
    public function check(int $postId, bool $force): void
    {
        if ($force) {
            return;
        }
        $holder = $this->lockedBy($postId);
        $reason = self::REASON_POST_LOCK;
        if ($holder === null) {
            $holder = $this->unsavedBy($postId);
            $reason = self::REASON_EDITOR_UNSAVED;
        }
        if ($holder === null) {
            return;
        }

        throw $this->lockedError(EngineError::class, $postId, $holder, $reason);
    }

    /** User id with unsaved Elementor editor work on $postId, other than the acting user; null when none. */
    public function unsavedBy(int $postId): ?int
    {
        if ($postId <= 0) {
            return null;
        }
        // Elementor 4.3.5 modules/mcp/utils/editor-sync-state.php Editor_Sync_State::unsaved_key() /
        // set_editor_unsaved(): transient "_elementor_editor_unsaved_{post_id}" = get_current_user_id()
        // of the editor that signalled unsaved work (EDITOR_UNSAVED_TTL 300 s). has_editor_unsaved()
        // only says whether it exists, not whose it is, so the value is read directly.
        $owner = ($this->transient)(self::unsavedKey($postId));

        return self::otherUser($owner, $this->currentUser());
    }

    /** The transient Elementor keeps per document while its editor has unsaved changes. */
    public static function unsavedKey(int $postId): string
    {
        // Elementor 4.3.5 modules/mcp/utils/editor-sync-state.php Editor_Sync_State::unsaved_key().
        return '_elementor_editor_unsaved_' . $postId;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
