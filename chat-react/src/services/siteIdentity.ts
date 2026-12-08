/**
 * Recovery when the page and its login session disagree about WHICH site this is.
 *
 * The backend answers the MCP handshake with "Site ID does not match
 * authenticated session" when the site id this page was rendered with is not the
 * site its connection token is bound to. That happens when the workspace behind
 * this install changed while the tab was open: support moved the site to another
 * workspace, or a different licence key was connected. The page keeps the OLD
 * site id from the moment it loaded, the session belongs to something else, and
 * nothing a retry can do will make them agree.
 *
 * It used to surface only as a red banner over a chat that could never work.
 * The right outcome is the same one a revoked licence gets: the reconnect
 * (Welcome) screen, where the right key can be entered.
 *
 * Order, and why:
 *   1. Reload once. A fresh page load re-reads the site id and token from PHP,
 *      and PHP already reconciles identity (and shows the reconnect screen itself
 *      when the backend refuses the stored licence). This is the cure for the
 *      innocent case: a site id that merely went stale in a long-lived tab.
 *   2. If the mismatch is back right after that reload, it is real: show the
 *      reconnect screen. Never reload twice in a row — that is a loop.
 */

export const SITE_MISMATCH_GUARD_KEY = 'ewb-site-mismatch-reload';
/** A mismatch this soon after our own reload is the real thing, not a stale page. */
export const SITE_MISMATCH_GUARD_MS = 2 * 60 * 1000;

type Store = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

export interface McpSetupErrorLike {
  error?: string;
  code?: string;
  reason?: string;
}

/**
 * The exact text the backend sends today, from both mismatch checks in the MCP
 * setup handler (backend src/index.js). It sends NO `code` or `reason`
 * for this error, so the message text is what detection really rests on, and
 * the matcher below is built from this one constant so the two cannot drift.
 *
 * Nothing in this repo can observe the backend: if the backend rewords the
 * message, recovery stops matching and the old red banner returns, and no test
 * here will fail. The durable fix is for the backend to send an explicit
 * `code: 'site_mismatch'` (both sends in its index.js), which this matcher
 * already accepts. Until then this constant must be updated with the backend.
 */
export const SITE_MISMATCH_BACKEND_MESSAGE = 'Site ID does not match authenticated session';

/**
 * Is this `mcp_setup_error` the site-identity mismatch? By the backend's message
 * text today. A `code` or `reason` of `site_mismatch` is also accepted so a
 * future backend can send one without a client change, but nothing emits it yet.
 */
export function isSiteIdentityMismatch(msg: McpSetupErrorLike | null | undefined): boolean {
  if (!msg) return false;
  if (msg.code === 'site_mismatch' || msg.reason === 'site_mismatch') return true;
  return (msg.error ?? '').toLowerCase().includes(SITE_MISMATCH_BACKEND_MESSAGE.toLowerCase());
}

/**
 * What to do about a mismatch right now: `'reload'` the first time, `'reconnect'`
 * (show the reconnect screen) if we already reloaded for it moments ago. When
 * storage is unavailable we cannot remember the reload, so we never risk a
 * reload loop and go straight to the reconnect screen.
 */
export function nextMismatchRecovery(store: Store | null, now: number = Date.now()): 'reload' | 'reconnect' {
  try {
    if (!store) return 'reconnect';
    const last = Number(store.getItem(SITE_MISMATCH_GUARD_KEY) ?? 0);
    if (last && now - last < SITE_MISMATCH_GUARD_MS) return 'reconnect';
    store.setItem(SITE_MISMATCH_GUARD_KEY, String(now));
    return 'reload';
  } catch {
    return 'reconnect';
  }
}

/** The handshake worked: forget the guard so a later, separate mismatch gets its own reload. */
export function clearMismatchGuard(store: Store | null): void {
  try { store?.removeItem(SITE_MISMATCH_GUARD_KEY); } catch { /* storage unavailable: nothing to clear */ }
}

/** Reload the page. A seam so tests can observe it without navigating jsdom. */
export function reloadPage(): void {
  window.location.reload();
}

/** sessionStorage, or null where the browser blocks it (private mode, sandboxed frames). */
export function safeSessionStorage(): Store | null {
  try { return window.sessionStorage; } catch { return null; }
}
