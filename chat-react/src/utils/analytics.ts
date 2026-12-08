/**
 * Frontend Analytics — relays events to backend via WebSocket
 *
 * Instead of loading posthog-js (bundle size + CSP issues in WP admin),
 * we send events to the backend which tracks them server-side via PostHog.
 * All events are prefixed with "fe_" by the backend to distinguish from server events.
 */

import { sanitizeUrl, sanitizeUrlProps, redactSecretPaths } from './sanitizeUrl';
import { takeEarlyErrors } from '../services/consoleCapture';
import { installPostHogLoader } from './posthogLoader';

type WsSender = (msg: Record<string, unknown>) => void;

let sendFn: WsSender | null = null;
let sessionStart: number = Date.now();
let focusedAt: number | null = null; // timestamp when tab was last focused

// ---- Consent: the one place that says whether any analytics may run ----
//
// "Share anonymous usage statistics" (Settings). Every path below reads it: the
// WebSocket relay, the PostHog SDK (load, capture, bug reports, early errors)
// and the consent the backend holds for this connection. It changes at once, in
// both directions, without a page reload.

/** wp_localize_script turns booleans into strings: '1' / '0' (and the type says boolean). */
function consentFromConfig(): boolean {
  // Opt-in: anything but an explicit yes is a no.
  if (typeof window === 'undefined') return false;
  const raw = (window.wposConfig ?? window.wpchatNext)?.analyticsEnabled as unknown;
  return raw === true || raw === 1 || raw === '1' || raw === 'true';
}

let analyticsOn = consentFromConfig();

/** Whether analytics is switched on right now. */
export function isAnalyticsEnabled(): boolean {
  return analyticsOn;
}

/**
 * Apply the person's choice immediately.
 *  - OFF: a pending SDK load is cancelled, a loaded SDK stops capturing
 *    (events, page-leave, errors, bug reports), errors collected so far are
 *    dropped, and the backend is told to stop recording this connection.
 *  - ON: the backend is told, a loaded SDK captures again, otherwise the SDK
 *    loads (errors from the time it was off are not sent).
 */
export function setAnalyticsEnabled(on: boolean): void {
  const was = analyticsOn;
  analyticsOn = on;
  try {
    const w = window as unknown as { __wpcAnalyticsEnabled?: boolean; wposConfig?: { analyticsEnabled?: unknown }; wpchatNext?: { analyticsEnabled?: unknown } };
    w.__wpcAnalyticsEnabled = on;
    // A reconnect authenticates with this value.
    for (const cfg of [w.wposConfig, w.wpchatNext]) if (cfg) cfg.analyticsEnabled = on;
  } catch {
    // Never break the app for analytics
  }
  // The backend decides per event, from the consent it holds for this connection.
  try {
    sendFn?.({ type: 'set_analytics_consent', enabled: on });
  } catch {
    // Never break the app for analytics
  }
  const ph = (window as any).posthog;
  if (!on) {
    clearPending();
    takeEarlyErrors(); // not sent, now or later
    try { if (ph && ph.__loaded && typeof ph.opt_out_capturing === 'function') ph.opt_out_capturing(); } catch { /* never break the app for analytics */ }
    return;
  }
  if (!was) takeEarlyErrors(); // errors from the time it was off stay unsent
  try {
    if (ph && ph.__loaded) {
      if (typeof ph.has_opted_out_capturing === 'function' && ph.has_opted_out_capturing() && typeof ph.opt_in_capturing === 'function') ph.opt_in_capturing({ captureEventName: false });
    } else if (connectedSeen) {
      // Switched on after the socket authenticated: the 'connected' handler
      // already ran while it was off, so nothing else would load the SDK.
      schedulePostHogLoad();
    }
  } catch {
    // Never break the app for analytics
  }
}

/**
 * Initialize analytics with a WebSocket send function
 * Call this once when the WebSocket connects.
 */
export function initAnalytics(wsSend: WsSender): void {
  sendFn = wsSend;
  sessionStart = Date.now();
  // If tab is currently visible, start tracking time
  if (!document.hidden) {
    focusedAt = Date.now();
  }
}

/**
 * Track an event via WebSocket relay to backend
 */
export function trackEvent(
  name: string,
  props?: Record<string, unknown>
): void {
  if (!sendFn || !analyticsOn) return;
  try {
    sendFn({
      type: 'track_event',
      event: name,
      properties: {
        ...props,
        session_duration_ms: Date.now() - sessionStart,
      },
    });
  } catch {
    // Never break the app for analytics
  }
}

/**
 * Track tab visibility — computes time spent on each blur and sends a single event
 */
export function trackVisibility(isVisible: boolean): void {
  const now = Date.now();
  if (isVisible) {
    // Tab gained focus — record the timestamp
    focusedAt = now;
  } else {
    // Tab lost focus — compute duration and send one event
    if (focusedAt !== null) {
      const durationMs = now - focusedAt;
      // Only track if user spent at least 1 second (ignore accidental flickers)
      if (durationMs >= 1000) {
        trackEvent('tab_time_spent', {
          duration_seconds: Math.round(durationMs / 1000),
        });
      }
      focusedAt = null;
    }
  }
}

/**
 * Flush any in-progress time-spent tracking (call before unload)
 */
export function flushTimeSpent(): void {
  if (focusedAt !== null) {
    const durationMs = Date.now() - focusedAt;
    if (durationMs >= 1000) {
      trackEvent('tab_time_spent', {
        duration_seconds: Math.round(durationMs / 1000),
      });
    }
    focusedAt = null;
  }
}

// ---- Convenience tracking functions ----

export const analytics = {
  // Conversation lifecycle
  conversationCreated: (id: string) =>
    trackEvent('conversation_created', { conversation_id: id }),
  conversationDeleted: (id: string) =>
    trackEvent('conversation_deleted', { conversation_id: id }),
  conversationRenamed: (id: string) =>
    trackEvent('conversation_renamed', { conversation_id: id }),
  conversationSwitched: (fromId: string | null, toId: string) =>
    trackEvent('conversation_switched', { from_id: fromId, to_id: toId }),

  // Tab management
  tabOpened: (tabId: string, tabType: string) =>
    trackEvent('tab_opened', { tab_id: tabId, tab_type: tabType }),
  tabClosed: (tabId: string) =>
    trackEvent('tab_closed', { tab_id: tabId }),
  tabSwitched: (fromTab: string | null, toTab: string) =>
    trackEvent('tab_switched', { from_tab: fromTab, to_tab: toTab }),

  // Chat interactions
  messageSent: (length: number, hasAttachments: boolean) =>
    trackEvent('message_sent', { message_length: length, has_attachments: hasAttachments }),
  messageCopied: () =>
    trackEvent('message_copied'),

  // First-run suggestions: ids only, never the prompt text.
  firstRunSuggestionsShown: () =>
    trackEvent('first_run_suggestions_shown'),
  firstRunSuggestionClicked: (suggestionId: string) =>
    trackEvent('first_run_suggestion_clicked', { suggestion_id: suggestionId }),
  firstRunSuggestionsToggled: (enabled: boolean, source: 'settings') =>
    trackEvent('first_run_suggestions_toggled', { enabled, source }),
  messageRetried: () =>
    trackEvent('message_retried'),

  // Settings & UI
  settingsOpened: () =>
    trackEvent('settings_opened'),
  settingsChanged: (setting: string, value: unknown) =>
    trackEvent('settings_changed', { setting, value }),
  agentSwitched: (fromAgent: string, toAgent: string) =>
    trackEvent('agent_switched', { from_agent: fromAgent, to_agent: toAgent }),
  modelSwitched: (model: string) =>
    trackEvent('model_switched', { model }),

  // File operations
  fileUploaded: (count: number, totalSize: number) =>
    trackEvent('file_uploaded', { file_count: count, total_size_bytes: totalSize }),
  fileRemoved: () =>
    trackEvent('file_removed'),

  // Browser preview
  previewOpened: () =>
    trackEvent('preview_opened'),
  previewClosed: () =>
    trackEvent('preview_closed'),

  // Errors visible to user
  errorDisplayed: (errorType: string, message: string) =>
    trackEvent('error_displayed', { error_type: errorType, error_message: message.substring(0, 200) }),

  // Search
  searchOpened: () =>
    trackEvent('search_opened'),
  searchPerformed: (query: string, resultCount: number) =>
    trackEvent('search_performed', { query_length: query.length, result_count: resultCount }),
};

/**
 * Clean up — no-op since we don't load any external SDK
 */
export function resetAnalytics(): void {
  sendFn = null;
}

// ---- PostHog browser SDK (events and error tracking; no screen recording) ----
//
// The SDK is bundled (utils/posthogLoader.ts installs window.__loadPostHog) and
// loads only after opt-in and after the socket has authenticated. Nothing is
// fetched from a remote host and nothing here records the screen.

declare global {
  interface Window {
    __loadPostHog?: (onReady?: () => void) => void;
    __phBeforeSend?: (event: PostHogEvent | null) => PostHogEvent | null;
  }
}

// ---- Error tracking (PostHog exception autocapture) ----

interface PostHogEvent {
  event?: string;
  properties?: Record<string, unknown>;
  $set?: Record<string, unknown>;
  $set_once?: Record<string, unknown>;
}

const REDACTED = '[redacted]';
const SECRET_PATTERNS: RegExp[] = [
  /\bBearer\s+[A-Za-z0-9._~+/=-]+/gi,
  /\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/g, // JWT
  /\b(token|key|api_key|secret|password|pass|auth|license|loginToken|invite|nonce|wpos_login|signature)=([^&\s"']+)/gi,
  /[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g, // email address
  /\b[A-Za-z0-9_-]{32,}\b/g, // long opaque keys (license, MCP, API)
];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * Strip anything that looks like a credential, a secret URL part or an email from
 * an error string. Same patterns as the backend's src/utils/scrubSecrets.js and
 * user-app's src/lib/scrubSecrets.ts; keep them identical.
 */
export function scrubSecrets(text: string): string {
  let out = redactSecretPaths(text); // /invite/<token>, /transfer/<token>
  for (const re of SECRET_PATTERNS) {
    out = out.replace(re, (match, name) => {
      if (UUID.test(match)) return match; // an id, not a secret
      return typeof name === 'string' && match.includes('=') ? `${name}=${REDACTED}` : REDACTED;
    });
  }
  return out;
}

/**
 * PostHog `before_send` hook (wired by ReactChatPage.php). Every event has the
 * secret query params of `$current_url` and `$referrer` redacted; `$exception`
 * events also have their messages scrubbed, since those can carry whatever a
 * failed request or URL held. Nothing else is touched.
 */
export function phBeforeSend(event: PostHogEvent | null): PostHogEvent | null {
  // Off means nothing leaves, whatever slipped past the SDK's own opt-out.
  if (!analyticsOn) return null;
  if (!event || !event.properties) return event;
  // Any event: a page URL can carry a secret (?token=, ?license=).
  event.properties.$current_url = sanitizeUrl(event.properties.$current_url);
  event.properties.$referrer = sanitizeUrl(event.properties.$referrer);
  // ...and so can any other URL-like property, and the person-profile sets
  // ($session_entry_url, $initial_current_url in $set_once).
  event.properties = sanitizeUrlProps(event.properties);
  if (event.$set) event.$set = sanitizeUrlProps(event.$set);
  if (event.$set_once) event.$set_once = sanitizeUrlProps(event.$set_once);
  if (event.event !== '$exception') return event;
  const props = event.properties;
  const list = props.$exception_list;
  if (Array.isArray(list)) {
    for (const ex of list) {
      if (ex && typeof ex.value === 'string') ex.value = scrubSecrets(ex.value);
    }
  }
  if (typeof props.$exception_message === 'string') {
    props.$exception_message = scrubSecrets(props.$exception_message);
  }
  return event;
}

if (typeof window !== 'undefined') {
  window.__phBeforeSend = phBeforeSend;
  installPostHogLoader();
}

/** Hand uncaught errors from before the SDK loaded to PostHog. */
export function flushEarlyErrors(): void {
  const ph = (window as any).posthog;
  if (!analyticsOn) { takeEarlyErrors(); return; }
  if (!ph || typeof ph.captureException !== 'function') return;
  for (const err of takeEarlyErrors()) {
    try {
      ph.captureException(err, { before_sdk_loaded: true });
    } catch {
      // Never break the app for analytics
    }
  }
}

/**
 * Apply the backend's PostHog settings from its `connected` message.
 *
 * The key is this tier's project; the PHP loader reads it before init. The
 * environment tags every event the plugin sends itself (replays, bug reports,
 * errors): prod, beta and dev shared one project with nothing telling them
 * apart. Before the SDK loads it is left for the loader to register; after,
 * it is registered here.
 */
export function applyAnalyticsTier(connected: { analyticsKey?: unknown; analyticsEnv?: unknown } | null | undefined): void {
  try {
    const w = window as unknown as { __wpcPostHogKey?: string; __wpcPostHogEnv?: string; posthog?: any };
    if (typeof connected?.analyticsKey === 'string' && /^phc_[A-Za-z0-9]{20,}$/.test(connected.analyticsKey)) {
      w.__wpcPostHogKey = connected.analyticsKey;
    }
    if (typeof connected?.analyticsEnv === 'string' && /^[a-z]{2,20}$/.test(connected.analyticsEnv)) {
      w.__wpcPostHogEnv = connected.analyticsEnv;
      if (w.posthog && w.posthog.__loaded) w.posthog.register({ environment: connected.analyticsEnv });
    }
  } catch {
    // Never break the app for analytics
  }
}

/** Mark a filed bug report in PostHog. */
export function captureBugReported(props: Record<string, unknown>): void {
  try {
    const ph = (window as any).posthog;
    if (!analyticsOn) return;
    if (ph && ph.__loaded) ph.capture('bug_reported', props);
  } catch {
    // Never break the app for analytics
  }
}

export const POSTHOG_SDK_DELAY_MS = 5_000; // after 'connected': load the bundled SDK chunk

let loadTimer: ReturnType<typeof setTimeout> | null = null;
/* The socket has authenticated at least once: the SDK may be loaded from now on, also when analytics is switched on later. */
let connectedSeen = false;

function clearPending(): void {
  if (loadTimer) { clearTimeout(loadTimer); loadTimer = null; }
}

/**
 * Called from the 'connected' handler. Loads the PostHog SDK after a short delay so
 * the ~300ms array.js parse stays out of the connect window. The loader is
 * idempotent, so a reconnect simply reschedules it. No-op while analytics is off
 * (switching it on later loads the SDK, see setAnalyticsEnabled).
 */
export function schedulePostHogLoad(): void {
  connectedSeen = true;
  if (!analyticsOn) return;
  if (typeof window.__loadPostHog !== 'function') return; // key missing
  clearPending();
  loadTimer = setTimeout(() => {
    loadTimer = null;
    if (analyticsOn) window.__loadPostHog?.(flushEarlyErrors);
  }, POSTHOG_SDK_DELAY_MS);
}

/** Cancel an SDK load that is still waiting (setAnalyticsEnabled(false) does this and more). */
export function cancelPostHogLoad(): void {
  clearPending();
}

/** Test seam. */
export function __resetPostHogLoadForTests(): void {
  clearPending();
  connectedSeen = false;
  analyticsOn = consentFromConfig();
}
