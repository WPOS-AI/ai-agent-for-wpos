import * as React from 'react';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * Lazy per-page widget loader for the SiteTree → Pages tab.
 *
 * Hits `GET /wpcursor-ewb/v2/pages/{page_id}/widgets` which returns the
 * WPOS widgets actually assigned to that page (read from `_elementor_data`,
 * filtered to `widgetType` starting with `ewb_`). The endpoint preserves
 * on-page order, so the tree dropdown lists widgets in the order Elementor
 * stores them on the page.
 *
 * Cache shape: per-pageId entries with their own load state. Multiple
 * mount points sharing the same pageId hit the same in-flight Promise
 * (no duplicate network calls). Subsequent mounts re-render straight
 * from cache.
 */

export interface PageWidget {
  /** Widget registry id (wpos_widgets.id). Null when the page
   *  references an `ewb_<name>` that no longer exists in the registry —
   *  surfaced anyway so the tree shows the orphan; `exists` is false. */
  id: number | null;
  /** Slug — the `ewb_<name>` widgetType with the prefix stripped. */
  name: string;
  /** Human title from the widget registry; falls back to `name`. */
  title: string;
  /** Elementor element_id — usable as a scroll-to / open-editor handle. */
  element_id: string | null;
  /** False when the widget exists on the page but not in the registry. */
  exists: boolean;
}

type Entry = {
  widgets: PageWidget[] | null;   // null = not loaded
  loading: boolean;
  error: string | null;
};

const cache = new Map<number, Entry>();
const inflight = new Map<number, Promise<PageWidget[]>>();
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

async function fetchPageWidgets(pageId: number): Promise<PageWidget[]> {
  const base = getRestBase();
  if (!base) return [];
  const headers: HeadersInit = {
    'Content-Type': 'application/json',
    'X-WP-Nonce': getNonce(),
  };
  const res = await fetch(
    `${base}/${REST_NS_EWB_V2}/pages/${pageId}/widgets`,
    { headers, credentials: 'same-origin' },
  );
  if (!res.ok) {
    // 404 = page not found / no Elementor data. Treat as "no widgets"
    // rather than an error so the tree just reads as flat.
    if (res.status === 404) return [];
    throw new Error(`HTTP ${res.status}`);
  }
  const data: { widgets?: PageWidget[] } = await res.json();
  return Array.isArray(data.widgets) ? data.widgets : [];
}

/** Kick off a fetch for `pageId` if one isn't already in flight or cached. */
export function ensurePageWidgetsLoaded(pageId: number): void {
  if (!Number.isFinite(pageId) || pageId <= 0) return;
  if (cache.has(pageId)) return;
  if (inflight.has(pageId)) return;
  cache.set(pageId, { widgets: null, loading: true, error: null });
  notifyAll();
  const p = fetchPageWidgets(pageId)
    .then((widgets) => {
      cache.set(pageId, { widgets, loading: false, error: null });
      return widgets;
    })
    .catch((err: unknown) => {
      cache.set(pageId, {
        widgets: [],
        loading: false,
        error: err instanceof Error ? err.message : String(err),
      });
      return [] as PageWidget[];
    })
    .finally(() => {
      inflight.delete(pageId);
      notifyAll();
    });
  inflight.set(pageId, p);
}

/** Forget every page's widget list so the next ensure/prefetch re-reads it —
 *  the agent (or another tab) may have placed or removed widgets. In-flight
 *  fetches are left to land; they are at most one request stale. */
export function invalidatePageWidgets(): void {
  for (const id of Array.from(cache.keys())) {
    if (!inflight.has(id)) cache.delete(id);
  }
  notifyAll();
}

/* Background prefetch, a few at a time. Firing one request per page at once
   (up to 100, each booting WordPress and parsing _elementor_data) saturated
   the browser's per-host connections exactly while the tree's first page
   preview was loading, and held that preview behind "Cooking preview". */
const BACKGROUND_CONCURRENCY = 3;
const queue: number[] = [];
let activeBackground = 0;

function pumpQueue(): void {
  while (activeBackground < BACKGROUND_CONCURRENCY && queue.length) {
    const id = queue.shift()!;
    if (cache.has(id) || inflight.has(id)) continue;
    ensurePageWidgetsLoaded(id);
    const p = inflight.get(id);
    if (!p) continue;
    activeBackground++;
    void p.finally(() => {
      activeBackground--;
      pumpQueue();
    });
  }
}

/** Queue `pageIds` for a low-priority fetch. A page someone opens meanwhile
 *  is still fetched at once through ensurePageWidgetsLoaded. */
export function prefetchPageWidgets(pageIds: number[]): void {
  for (const id of pageIds) {
    if (!Number.isFinite(id) || id <= 0 || cache.has(id) || queue.includes(id)) continue;
    queue.push(id);
  }
  pumpQueue();
}

/**
 * React hook: subscribe to the shared per-page widget cache. Components
 * call `ensurePageWidgetsLoaded(pageId)` to trigger a fetch (usually on
 * tree-expand); this hook just returns the latest cached state for every
 * pageId and re-renders consumers whenever any entry changes.
 *
 * Returned `widgetsByPageId` is a fresh object on each notification so
 * downstream `useMemo` deps catch the change.
 */
export function useWidgetsForPage(): {
  widgetsByPageId: Record<number, PageWidget[]>;
  loadingByPageId: Record<number, boolean>;
} {
  const [, force] = React.useState(0);
  React.useEffect(() => {
    const l = () => force((n) => n + 1);
    listeners.add(l);
    return () => { listeners.delete(l); };
  }, []);

  const widgetsByPageId: Record<number, PageWidget[]> = {};
  const loadingByPageId: Record<number, boolean> = {};
  for (const [pageId, entry] of cache) {
    widgetsByPageId[pageId] = entry.widgets ?? [];
    loadingByPageId[pageId] = entry.loading;
  }
  return { widgetsByPageId, loadingByPageId };
}
