import * as React from 'react';

/**
 * The member's permission flags, kept current while the page stays open.
 *
 * THE PROBLEM THIS SOLVES. The flags arrive once, at page render, through
 * wp_localize_script — so a page render was the only thing that refreshed them.
 * An owner who switched "View connectors" off for an operator watched that
 * operator keep the tab until they happened to reload, which on a panel
 * somebody leaves open all day is effectively never. The grant was live on the
 * server and stale on the screen.
 *
 * So the flags are polled. `window.wposConfig` seeds the first paint, which
 * keeps the panel correct from the first frame and costs no request; after that
 * this is the source of truth for what is drawn.
 *
 * PRESENTATION ONLY, all of it — and that is what makes polling the right
 * shape rather than a compromise. Nothing here decides anything: every route
 * behind every control calls Security::memberGrantState on its own authority
 * and refuses there. So the worst a stale flag can do is draw a button whose
 * request is then refused with a message that explains why, which is a far
 * better failure than a control that vanishes mid-click.
 *
 * WHY IT POLLS RATHER THAN LISTENS. There is a WebSocket, but it carries chat
 * and its lifetime is the conversation's, not the panel's — the Connectors tab
 * is frequently open with no socket at all. A small GET on an interval works
 * everywhere the panel does, and matches what the WPOS dashboard already does
 * for the same problem (ViewerStateWatcher polls /api/workspace/me).
 *
 * WHAT THE POLL COSTS, which is the thing that has to be budgeted rather than
 * assumed. `/member-permissions` is NOT a cheap local read: the WP route calls
 * Security::memberAffordancesForDisplay, which makes a blocking server-side
 * request to the WPOS backend and is deliberately never cached, because a
 * cached grant is a revoked permission that still works. So one browser poll is
 * one PHP request AND one backend request. A fixed five-second interval, which
 * is what this used to be, is 720 of those an hour, per open tab, forever —
 * including all night on a tab nobody is looking at. That is what the pacing
 * below exists to stop; see SCHEDULING.
 *
 * `known: false` is the backend saying it could not be reached. The previous
 * flags are KEPT rather than cleared: the routes refuse regardless, so a hint
 * that is briefly stale costs nothing, while a panel that empties itself on
 * every network hiccup is a bug people report.
 */

export interface MemberPermissionFlags {
  memberRole: string;
  canBuyCredits: string;
  canHandoff: string;
  canUpdatePlugin: string;
  canMigrate: string;
  canViewConnectors: string;
  canConnectConnectors: string;
  canDisconnectConnectors: string;
  canViewHosting: string;
  canConnectHosting: string;
  canDisconnectHosting: string;
  canViewReferrals: string;
  canShareReferrals: string;
}

const FLAG_KEYS: (keyof MemberPermissionFlags)[] = [
  'memberRole',
  'canBuyCredits',
  'canHandoff',
  'canUpdatePlugin',
  'canMigrate',
  'canViewConnectors',
  'canConnectConnectors',
  'canDisconnectConnectors',
  'canViewHosting',
  'canConnectHosting',
  'canDisconnectHosting',
  'canViewReferrals',
  'canShareReferrals',
];

/** What the page was rendered with. '' anywhere means "not known".
 *
 *  Written out field by field rather than looped over FLAG_KEYS: the config
 *  type declares these individually and has no index signature, so a loop
 *  would need a cast — and a cast here is exactly how a renamed field starts
 *  silently reading `undefined` instead of failing the build. */
function seedFromConfig(): MemberPermissionFlags {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return {
    memberRole: cfg?.memberRole ?? '',
    canBuyCredits: cfg?.canBuyCredits ?? '',
    canHandoff: cfg?.canHandoff ?? '',
    canUpdatePlugin: cfg?.canUpdatePlugin ?? '',
    canMigrate: cfg?.canMigrate ?? '',
    canViewConnectors: cfg?.canViewConnectors ?? '',
    canConnectConnectors: cfg?.canConnectConnectors ?? '',
    canDisconnectConnectors: cfg?.canDisconnectConnectors ?? '',
    canViewHosting: cfg?.canViewHosting ?? '',
    canConnectHosting: cfg?.canConnectHosting ?? '',
    canDisconnectHosting: cfg?.canDisconnectHosting ?? '',
    canViewReferrals: cfg?.canViewReferrals ?? '',
    canShareReferrals: cfg?.canShareReferrals ?? '',
  };
}

/* SCHEDULING.
 *
 * The requirement is "an owner flips a switch and the member sees it within a
 * few seconds", but only while the member is actually there. Those are two
 * different states, and a fixed interval cannot tell them apart — so it paid
 * the fast price for the idle case too, every five seconds, hidden tab or not,
 * all day.
 *
 * So the interval is not fixed. It starts fast, and each poll that comes back
 * UNCHANGED doubles it up to a ceiling; anything suggesting a person is present
 * puts it straight back to fast. A panel being watched behaves as it did
 * before. A panel left open on a second monitor decays to one request every two
 * minutes within about five, and a hidden tab stops asking altogether. Same
 * responsiveness, two orders of magnitude less traffic — that is the trade.
 *
 * The reset triggers are the honest signals that someone is looking:
 *   - the tab becoming visible, or the window taking focus — the "I just came
 *     back to look at this" case, which also reads immediately;
 *   - a pointer or key event anywhere on the page — someone is working here, so
 *     tighten the cadence, but do NOT read on the event itself. Fetching per
 *     interaction is exactly how a poll becomes a flood while somebody types. */
const FAST_MS = 10_000;
const SLOW_MS = 120_000;

/* No two requests closer together than this, whatever asked for them. Focus and
   visibilitychange BOTH fire on a single alt-tab, several panels mount this
   hook at once, and each of those would otherwise be its own round trip for the
   one answer. */
const MIN_GAP_MS = 5_000;

let cached: MemberPermissionFlags | null = null;
const subscribers = new Set<(f: MemberPermissionFlags) => void>();
let timer: number | null = null;
let inFlight = false;
let delay = FAST_MS;
let lastFetchAt = 0;

/* Set once the config turns out to carry no restUrl. There is no request to
   make on this page and there never will be, so the timer is not worth keeping
   — without this the schedule loop spins forever doing nothing. */
let unavailable = false;

function changed(a: MemberPermissionFlags, b: MemberPermissionFlags): boolean {
  return FLAG_KEYS.some((k) => a[k] !== b[k]);
}

function clearTimer(): void {
  if (timer === null) return;
  window.clearTimeout(timer);
  timer = null;
}

/** Arm the next poll, replacing any already armed. */
function schedule(): void {
  clearTimer();
  if (unavailable || subscribers.size === 0) return;
  /* Nothing is on screen to be wrong while the tab is hidden, and the
     visibility handler reads on the way back — so a backgrounded tab costs
     nothing at all, rather than a request every interval until morning. */
  if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
  timer = window.setTimeout(tick, delay);
}

async function tick(): Promise<void> {
  timer = null;
  await refresh();
  schedule();
}

/**
 * Read the flags, unless one is already in flight or the last one was too
 * recent. `force` skips the recency check only — never the in-flight one.
 */
async function refresh(force = false): Promise<void> {
  /* One request in flight at a time. Several panels mount this hook and a
     refocus can fire while a poll is already going; without this the same
     answer is fetched three times and the flags flap. */
  if (inFlight) return;
  if (!force && Date.now() - lastFetchAt < MIN_GAP_MS) return;

  const cfg = window.wposConfig ?? window.wpchatNext;
  const restUrl = cfg?.restUrl;
  const nonce = cfg?.nonce;
  if (!restUrl) {
    unavailable = true;
    clearTimer();
    return;
  }

  inFlight = true;
  lastFetchAt = Date.now();
  try {
    const res = await fetch(`${restUrl.replace(/\/$/, '')}/member-permissions`, {
      credentials: 'same-origin',
      headers: nonce ? { 'X-WP-Nonce': nonce } : {},
    });
    /* A refusal — a stale nonce is the usual one — does not get better by being
       asked again in ten seconds. Back off the same way a network error does,
       or a logged-out tab sits there generating 403s for as long as it is
       open. */
    if (!res.ok) {
      delay = Math.min(delay * 2, SLOW_MS);
      return;
    }
    const body = await res.json();

    /* Not known means the backend could not be reached. Keep what we have —
       see the note at the top about why this is deliberate. */
    if (!body || body.known !== true) {
      delay = Math.min(delay * 2, SLOW_MS);
      return;
    }

    const next = {} as MemberPermissionFlags;
    for (const k of FLAG_KEYS) next[k] = typeof body[k] === 'string' ? body[k] : '';

    if (cached === null || changed(cached, next)) {
      cached = next;
      /* Something moved. Watch closely for a while: permission edits arrive in
         clusters — an owner flipping one switch is usually flipping three. */
      delay = FAST_MS;
      subscribers.forEach((fn) => fn(next));
    } else {
      /* The same answer as last time. Ask less often, up to the ceiling. */
      delay = Math.min(delay * 2, SLOW_MS);
    }
  } catch {
    /* Network failure is the `known: false` case by another route. Silence is
       correct: the flags stand, the routes refuse, nothing is drawn wrongly.

       Backing off here too, deliberately: an unreachable backend is the one
       situation where retrying hard is both useless and most expensive, since
       every attempt is a PHP request that blocks until it times out. */
    delay = Math.min(delay * 2, SLOW_MS);
  } finally {
    inFlight = false;
  }
}

/** Someone is looking: back to the fast cadence, and read now. */
function wake(): void {
  delay = FAST_MS;
  void refresh();
  schedule();
}

/** Someone is working on this page: back to the fast cadence, silently. */
function onActivity(): void {
  /* Already fast — and returning here is not just an optimisation. schedule()
     re-arms the timer from zero, so calling it on every keystroke would push
     the next poll permanently out of reach and the flags would never refresh
     at all while somebody was typing. */
  if (delay === FAST_MS) return;
  delay = FAST_MS;
  schedule();
}

function onVisibility(): void {
  if (document.visibilityState === 'visible') wake();
  else clearTimer();
}

function start(): void {
  window.addEventListener('focus', wake);
  document.addEventListener('visibilitychange', onVisibility);
  /* Passive and capturing, so this never interferes with a handler below it and
     never delays a scroll. It does no work beyond one comparison in the common
     case — see onActivity. */
  document.addEventListener('pointerdown', onActivity, { capture: true, passive: true });
  document.addEventListener('keydown', onActivity, { capture: true, passive: true });
  schedule();
}

function stop(): void {
  clearTimer();
  window.removeEventListener('focus', wake);
  document.removeEventListener('visibilitychange', onVisibility);
  document.removeEventListener('pointerdown', onActivity, { capture: true });
  document.removeEventListener('keydown', onActivity, { capture: true });
}

/**
 * Subscribe to the live flags. Seeded synchronously from the page's config, so
 * the first render is already correct and nothing flashes.
 */
export function useMemberPermissions(): MemberPermissionFlags {
  const [flags, setFlags] = React.useState<MemberPermissionFlags>(() => cached ?? seedFromConfig());

  React.useEffect(() => {
    const first = subscribers.size === 0;
    subscribers.add(setFlags);

    /* Poll only while something is mounted, and share one timer between every
       consumer — the Settings panel and the Connectors panel both want these,
       and two intervals would double the traffic for one answer.

       Only the FIRST subscriber arms anything. The later ones are the same
       question asked by a different component, already answered by `cached`,
       and having each of them read on mount is how opening a panel used to
       cost a burst of identical requests. */
    if (first) {
      delay = FAST_MS;
      start();
      void refresh();
    }

    return () => {
      subscribers.delete(setFlags);
      if (subscribers.size === 0) stop();
    };
  }, []);

  return flags;
}

/** Test seam: forget the shared state between cases. */
/**
 * The "View connectors" grant, read once and WITHOUT subscribing. For callers
 * that only need to decide whether to do something now (the boot warm-up);
 * useMemberPermissions() polls for as long as something is mounted, and the
 * app root is always mounted. Same rule as useConnectorGrants: unknown counts as
 * allowed, only an explicit '0' hides.
 */
export function peekCanViewConnectors(): boolean {
  return (cached ?? seedFromConfig()).canViewConnectors !== '0';
}

/** The "View hosting" grant, read once without subscribing (see above). */
export function peekCanViewHosting(): boolean {
  return (cached ?? seedFromConfig()).canViewHosting !== '0';
}

export function __resetMemberPermissions(): void {
  cached = null;
  subscribers.clear();
  stop();
  inFlight = false;
  unavailable = false;
  delay = FAST_MS;
  lastFetchAt = 0;
}
