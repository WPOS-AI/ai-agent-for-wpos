import * as React from 'react';

/** Handled in App.tsx, next to the equivalent 'open-support-tab'. */
export const OPEN_REFERRALS_EVENT = 'open-referrals-tab';

/**
 * Open Settings → Referrals inside the plugin. Used by the left-rail gift card
 * and the out-of-credits modal: the whole programme (link, QR, share, stats,
 * invitees) lives in that tab, so neither sends the owner out to the dashboard.
 *
 * An event rather than layout setters: on the empty "What are we building
 * today?" screen the right panel is not mounted at all, and only App owns the
 * state that reveals it — the same reason Support links use 'open-support-tab'.
 *
 * `afterOpen` lets a caller close itself (the modal) once the panel is showing.
 */
export function useOpenReferrals(afterOpen?: () => void): () => void {
  return React.useCallback(() => {
    window.dispatchEvent(new Event(OPEN_REFERRALS_EVENT));
    afterOpen?.();
  }, [afterOpen]);
}
