import * as React from 'react';
import { analytics } from '../utils/analytics';
import { feedbackApi } from '../services/feedbackApi';
import { showFeedbackPrompt } from './useFeedbackPrompt';

/*
 * Reports that the user actually looked at a delivered page -- the "seen"
 * half of "delivered -> seen -> settled -> ask" (see
 * deliverableFeedbackService.js on the backend, which decides whether a view
 * actually unblocks a feedback ask). Fires at most once per URL, after the
 * preview has been open for DWELL_MS, or sooner if the user scrolls it.
 *
 * The frontend reports every real view unconditionally and lets the backend
 * decide whether it matters -- there is no local notion of "is this page a
 * pending deliverable", and asking the backend first would just be a second
 * round trip before the one that actually records anything.
 *
 * If the deliverable was already settled (nothing has gone wrong since
 * delivery), the backend asks right in the `seen` response rather than
 * waiting for a turn that may never come -- a view with no further chat
 * message would otherwise never be asked about. That claimed ask MUST be
 * shown here: the backend already counted it against the deliverable's
 * prompt budget and the account's daily cap, so dropping it silently would
 * waste the ask rather than just delay it.
 */

const DWELL_MS = 8000;

// Never re-report the same URL twice in one page session (tab switches, a
// remounted panel, reopening the same chat) -- the backend's markSeen is
// already idempotent, but there is no reason to keep calling it.
const reported = new Set<string>();

export interface PreviewSeenBeacon {
  /**
   * Call from the preview's onLoad with its (possibly cross-origin)
   * contentWindow, to also fire on a scroll inside the previewed page.
   * Safe to call on every load -- it detaches the previous document's
   * listener before attaching to the fresh one. A cross-origin window
   * throws on first use and is silently skipped; the dwell timer alone
   * still covers that case.
   */
  watchScroll: (win: Window | null | undefined) => void;
}

export function usePreviewSeenBeacon(url: string | null | undefined): PreviewSeenBeacon {
  const urlRef = React.useRef(url);
  urlRef.current = url;
  const detachRef = React.useRef<(() => void) | undefined>(undefined);

  const report = React.useCallback(() => {
    const u = urlRef.current;
    if (!u || reported.has(u)) return;
    reported.add(u);
    analytics.previewOpened();
    feedbackApi.seen({ url: u })
      .then((res) => showFeedbackPrompt(res?.prompt))
      .catch(() => { /* best-effort; a later view (or page load) retries */ });
  }, []);

  React.useEffect(() => {
    if (!url || reported.has(url)) return;
    const timer = window.setTimeout(report, DWELL_MS);
    return () => window.clearTimeout(timer);
  }, [url, report]);

  React.useEffect(() => () => { detachRef.current?.(); detachRef.current = undefined; }, []);

  const watchScroll = React.useCallback((win: Window | null | undefined) => {
    detachRef.current?.();
    detachRef.current = undefined;
    if (!win) return;
    try {
      const onScroll = () => report();
      win.addEventListener('scroll', onScroll, { passive: true });
      detachRef.current = () => { try { win.removeEventListener('scroll', onScroll); } catch { /* document already gone */ } };
    } catch { /* cross-origin -- the dwell timer still covers it */ }
  }, [report]);

  return { watchScroll };
}

/** Test helper: forget everything, as a fresh page load would. */
export function resetPreviewSeenBeacon(): void {
  reported.clear();
}
