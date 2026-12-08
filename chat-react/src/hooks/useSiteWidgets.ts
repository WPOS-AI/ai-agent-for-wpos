import * as React from 'react';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * Fetches the EWB widget registry for the SiteTreePanel's **Components** tab.
 *
 * The Components tab is a flat, alphabetised library of the registered EWB
 * widgets (`wpos_widgets`) — Header / Footer / Hero / Checkout Header /
 * etc. Each row is the source-of-truth for one component's HTML/Twig, CSS and
 * JS, so selecting a file scopes the code view to that widget's own templates
 * via `useWidgetSource(id)` — byte-for-byte the same scoping the Pages tab
 * already uses for on-page widgets. No full-page source is ever loaded.
 *
 * Mirrors the auth + cache pattern in useSiteComponents (shared module-level
 * cache + pub/sub so multiple mount points stay in sync). One in-flight Promise
 * per page-load; subsequent consumers re-render straight from the cache.
 */

export interface SiteWidget {
  /** Widget registry id (wpos_widgets.id). Feeds /v2/widgets/{id}. */
  id: number;
  /** Canonical slug (e.g. "f1_footer") — used as the filename base. */
  name: string;
  /** Human title from the registry; falls back to name. */
  title: string;
  /** UNIX ms; 0 when WP didn't return a modified time. */
  modified: number;
}

let cache: SiteWidget[] | null = null;
let inflight: Promise<SiteWidget[]> | null = null;
const listeners = new Set<() => void>();
function notifyAll() { for (const l of listeners) l(); }

function getRestBase(): string | null {
  const cfg = window.wposConfig ?? window.wpchatNext;
  if (!cfg?.restUrl) return null;
  return cfg.restUrl.replace(/\/wp-json\/.*$/, '/wp-json');
}
function getNonce(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return cfg?.nonce || '';
}

interface WidgetRow { id: number; name?: string; title?: string; is_active?: boolean; updated_at?: string }
interface ListResponse {
  widgets?: WidgetRow[];
  pagination?: { current_page?: number; total_pages?: number };
}

async function fetchAll(): Promise<SiteWidget[]> {
  const base = getRestBase();
  if (!base) return [];
  const headers: HeadersInit = {
    'Content-Type': 'application/json',
    'X-WP-Nonce': getNonce(),
  };
  const rows: WidgetRow[] = [];
  /* The list endpoint paginates (max 100/page). Walk every page so the tab
     surfaces the whole registry — `total_pages` from the first response
     bounds the loop. Active widgets only; toggled-off widgets aren't
     editable components. */
  try {
    let page = 1;
    let totalPages = 1;
    do {
      const res = await fetch(
        `${base}/${REST_NS_EWB_V2}/widgets?per_page=100&status=1&order_by=title&order=ASC&page=${page}`,
        { headers, credentials: 'same-origin' },
      );
      if (!res.ok) break;
      const data: ListResponse = await res.json();
      for (const w of data.widgets ?? []) rows.push(w);
      totalPages = Math.max(1, Number(data.pagination?.total_pages) || 1);
      page += 1;
    } while (page <= totalPages);
  } catch { return []; }

  const out: SiteWidget[] = rows.map((r) => ({
    id: Number(r.id),
    name: r.name || `widget_${r.id}`,
    title: (r.title || r.name || `Widget #${r.id}`).trim(),
    modified: r.updated_at ? Date.parse(`${r.updated_at}Z`) || 0 : 0,
  }));
  out.sort((a, b) => a.title.localeCompare(b.title, undefined, { sensitivity: 'base' }));
  return out;
}

/* Ids already asked about by refreshSiteWidgetsFor — one refetch per unknown
   id, so an id that really doesn't exist can't loop. */
const missedIds = new Set<number>();

/**
 * The cache is loaded once per page-load, so a widget the agent created (or
 * synced active) since then isn't in it — and the preview follower, which
 * maps widget_id → the slug the page's DOM is keyed on, then couldn't outline
 * the widget it was editing. Refetch when an unknown id turns up.
 */
export function refreshSiteWidgetsFor(id: number): void {
  if (!Number.isFinite(id) || missedIds.has(id) || inflight) return;
  if (cache?.some((w) => w.id === id)) return;
  missedIds.add(id);
  inflight = fetchAll().then((items) => {
    // A failed refetch returns []; keep what we had rather than blank it.
    if (items.length || !cache) cache = items;
    inflight = null;
    notifyAll();
    return items;
  });
}

/** Re-fetch the registry unconditionally — a widget created outside this tab
 *  (or by the agent) since page load. A failed refetch keeps the old list. */
export function refreshSiteWidgets(): void {
  if (inflight) return;
  inflight = fetchAll().then((items) => {
    if (items.length || !cache) cache = items;
    inflight = null;
    notifyAll();
    return items;
  });
}

/** Fill the cache in the background (app boot) so the first tab that needs
 *  it doesn't wait on it. No-op when cached or already fetching. */
export function preloadSiteWidgets(): void {
  if (cache !== null || inflight) return;
  inflight = fetchAll().then((items) => {
    cache = items;
    inflight = null;
    notifyAll();
    return items;
  });
}

export function useSiteWidgets(): { widgets: SiteWidget[]; loading: boolean } {
  const [, force] = React.useState(0);
  const subscribe = React.useCallback(() => {
    const l = () => force((n) => n + 1);
    listeners.add(l);
    return () => { listeners.delete(l); };
  }, []);
  React.useEffect(subscribe, [subscribe]);

  React.useEffect(preloadSiteWidgets, []);

  return { widgets: cache ?? [], loading: cache === null };
}
