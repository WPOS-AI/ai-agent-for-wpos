/**
 * Handoff-mode lockout helpers.
 *
 * Handoff mode hands a site to a client. Chat can be re-exposed to them via the
 * `show_chat` flag, but Settings must stay locked either way — the handoff card
 * promises "Settings are locked behind a password", and the panel exposes
 * license, usage, account and connector state that isn't the client's to see.
 *
 * Before `show_chat` existed the lockout was implicit: handoff skipped
 * ReactChatPage entirely, so the whole app (Settings included) never mounted.
 * Now that chat can mount during handoff, the lockout has to be explicit.
 *
 * This is UI-level only, and deliberately so — the REST layer is the real
 * boundary and already enforces it (every settings write returns 409 while
 * handoff is active, and secrets are masked on read). This just stops the
 * client being shown doors that will only slam in their face.
 */

/** Read the PHP-injected config, tolerating either global name. */
function readConfig(): { handoffMode?: boolean | string } | undefined {
  if (typeof window === 'undefined') return undefined;
  return window.wposConfig ?? window.wpchatNext;
}

/**
 * True when handoff mode is active, regardless of whether chat is visible.
 *
 * wp_localize_script drops real booleans, so PHP sends '1'/'0'. Treat '0' and
 * '' as off and anything truthy as on.
 */
export function isHandoffLocked(): boolean {
  const raw = readConfig()?.handoffMode;
  if (raw === undefined || raw === null) return false;
  if (typeof raw === 'string') return raw !== '' && raw !== '0';
  return Boolean(raw);
}
