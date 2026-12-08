/**
 * Tiny pub/sub for pre-filling the Report-a-Bug form's "What went wrong?"
 * field. Mirrors ticketFocusBus — same "pending + listeners" lifecycle.
 *
 * Producer: ChatInput's `openBugReport` — when the user clicks "Report issue"
 *           on an error notification, it seeds the failing banner's message as
 *           the bug title so the report opens with the issue already described.
 * Consumer: ReportBugModal — reads `consume()` on mount (covers the case where
 *           the bug tab mounts AFTER the seed call) and `subscribe()` for live
 *           updates when the tab is already open. The value lands in the
 *           editable `title` state, so the user can refine it before sending.
 */
let pending: string | null = null;
const listeners = new Set<(title: string) => void>();

export const bugPrefillBus = {
  set(title: string): void {
    const t = (title ?? '').trim();
    if (!t) return;
    pending = t;
    for (const l of listeners) {
      try { l(t); } catch { /* keep other subscribers alive */ }
    }
  },
  consume(): string | null {
    const t = pending;
    pending = null;
    return t;
  },
  subscribe(fn: (title: string) => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
};
