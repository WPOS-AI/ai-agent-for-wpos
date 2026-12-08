/**
 * Tiny pub/sub for focusing a specific connector in the Connectors panel
 * (SettingsPanel's ConnectorsContent). Mirrors mediaFocusBus /
 * skillFocusBus — same "pending + listeners" lifecycle.
 *
 * Producer (today): the universal search inside NewTabLauncher.
 * Consumer: ConnectorsContent — reads `consume()` on mount and
 *           `subscribe()` for live updates while open.
 */
export interface ConnectorFocusTarget {
  /** Composio toolkit slug when known — useful for exact-match scrolling
   *  later. Today only `name` is consumed (drives the search input). */
  slug?: string;
  /** Display name of the connector ("WooCommerce", "Stripe", …) — used
   *  verbatim as the search query so the visible list reduces to that
   *  connector's card. */
  name: string;
}

let pending: ConnectorFocusTarget | null = null;
const listeners = new Set<(t: ConnectorFocusTarget) => void>();

export const connectorFocusBus = {
  focus(target: ConnectorFocusTarget): void {
    if (!target?.name) return;
    pending = target;
    for (const l of listeners) {
      try { l(target); } catch { /* keep other subscribers alive */ }
    }
  },
  consume(): ConnectorFocusTarget | null {
    const t = pending;
    pending = null;
    return t;
  },
  subscribe(fn: (t: ConnectorFocusTarget) => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
};
