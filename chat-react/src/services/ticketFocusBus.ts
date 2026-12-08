/**
 * Tiny pub/sub for opening a specific support ticket in the SupportPanel.
 * Mirrors connectorFocusBus / mediaFocusBus / skillFocusBus — same
 * "pending + listeners" lifecycle.
 *
 * Producer: ReportBugModal — after a bug report is filed it focuses the new
 *           ticket and switches the right panel to Support, so the report
 *           lands "in the form of a message" (issue #227).
 * Consumer: SupportPanel — reads `consume()` on mount (covers the case where
 *           the panel mounts AFTER the focus call) and `subscribe()` for live
 *           updates while it's already open.
 */
export interface TicketFocusTarget {
  /** Backend ticket id to open in the detail pane. */
  id: string;
}

let pending: TicketFocusTarget | null = null;
const listeners = new Set<(t: TicketFocusTarget) => void>();

export const ticketFocusBus = {
  focus(target: TicketFocusTarget): void {
    if (!target?.id) return;
    pending = target;
    for (const l of listeners) {
      try { l(target); } catch { /* keep other subscribers alive */ }
    }
  },
  consume(): TicketFocusTarget | null {
    const t = pending;
    pending = null;
    return t;
  },
  subscribe(fn: (t: TicketFocusTarget) => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
};
