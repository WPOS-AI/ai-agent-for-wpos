import * as React from 'react';

/**
 * Fetches the site's WordPress pages via the core REST API
 * (`/wp-json/wp/v2/pages`) for the URL-pill page-picker (Figma 4880:395).
 * Authenticated with the same X-WP-Nonce the rest of the plugin uses, so
 * drafts are included for logged-in admins.
 *
 * Returns BOTH pages and posts (discriminated by `type`). The picker's
 * Pages tab filters to `type === 'page'`; the Blog Posts tab filters to
 * `type === 'post'`. Keeping them in one shared list (rather than a
 * separate posts hook) means a single fetch + cache + refresh path feeds
 * every consumer, and the page-select handler can resolve a clicked row
 * by URL across both kinds without caring which tab it came from.
 *
 * Module-level cache shared across consumers — the picker mounts inside
 * PagePreviewPanel and WidgetPreviewPanel, both of which would otherwise
 * fetch independently. First call kicks off a single in-flight request;
 * subsequent renders read the cache.
 */

export interface SitePage {
  id: number;
  title: string;
  url: string;
  /** UNIX ms; 0 if WP didn't return a modified date. */
  modified: number;
  status: string;
  type: 'page' | 'post';
}

let cache: SitePage[] | null = null;
let inflight: Promise<SitePage[]> | null = null;
/* Whether the last completed fetch failed outright — both kinds errored, or
   there was nowhere to fetch from. Kept because the two states it separates
   look identical downstream: fetchKind swallows failures into [], so a site
   whose REST API 403s and a site with genuinely no content both arrive as an
   empty list, and PreviewPendingPanel told the second one's story for both. */
let lastFetchFailed = false;
/* Pub/sub so every consumer re-renders when the shared cache updates.
   Without this, each `useSitePages()` call site has its own React state
   and a refresh triggered in one consumer (e.g., the page-picker dropdown)
   leaves the others (PagePreviewPanel) reading the stale snapshot they
   captured at mount. */
const listeners = new Set<() => void>();
function notifyAll() {
  for (const l of listeners) l();
}

/** The shared page list as last fetched, for code outside a component (the
 *  run-completion step resolves an edited page id to its permalink). */
export function getCachedSitePages(): SitePage[] {
  return cache ?? [];
}

function getRestBase(): string | null {
  const cfg = window.wposConfig ?? window.wpchatNext;
  if (!cfg?.restUrl) return null;
  // restUrl looks like 'https://site.com/wp-json/wpcursor/v1/'. Strip the
  // namespace to get the core REST root '/wp-json/'.
  return cfg.restUrl.replace(/\/wp-json\/.*$/, '/wp-json');
}

function getNonce(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return cfg?.nonce || '';
}

/* HTML-entity decode for WP REST `title.rendered`, which arrives with the
   classic WP entity transforms (&#8217;, &amp;, etc.). Plain text only. */
function decodeEntities(s: string): string {
  if (!s) return '';
  if (typeof document !== 'undefined') {
    const ta = document.createElement('textarea');
    ta.innerHTML = s;
    return ta.value;
  }
  return s;
}

function stripHtml(s: string): string {
  return decodeEntities(s.replace(/<[^>]*>/g, '')).trim();
}

async function fetchAll(): Promise<SitePage[]> {
  const base = getRestBase();
  if (!base) {
    lastFetchFailed = true;
    return [];
  }
  const headers: HeadersInit = {
    'Content-Type': 'application/json',
    'X-WP-Nonce': getNonce(),
  };
  const fields = '_fields=id,title,link,modified_gmt,status,type';
  /* `failures` counts the kinds that could not be read at all — distinct from
     a kind that read fine and held nothing. */
  let failures = 0;
  const fetchKind = async (kind: 'pages' | 'posts', perPage: number): Promise<SitePage[]> => {
    try {
      const res = await fetch(`${base}/wp/v2/${kind}?per_page=${perPage}&${fields}&status=publish,draft,private,future`, {
        headers,
        credentials: 'same-origin',
      });
      if (!res.ok) {
        failures += 1;
        return [];
      }
      const raw: Array<{ id: number; title?: { rendered?: string }; link?: string; modified_gmt?: string; status?: string }>
        = await res.json();
      return raw.map((r) => ({
        id: r.id,
        title: stripHtml(r.title?.rendered ?? '') || '(untitled)',
        url: r.link || '',
        modified: r.modified_gmt ? Date.parse(`${r.modified_gmt}Z`) || 0 : 0,
        status: r.status || 'publish',
        type: kind === 'pages' ? 'page' : 'post',
      }));
    } catch {
      failures += 1;
      return [];
    }
  };

  /* Fetch pages and posts in parallel. Posts feed the picker's dedicated
     Blog Posts tab; they're tagged `type: 'post'` by fetchKind so the
     consumers can split the combined list by tab. */
  const [pages, posts] = await Promise.all([
    fetchKind('pages', 100),
    fetchKind('posts', 100),
  ]);
  /* Drop pages whose title is exactly a global-area name. On Divi (and
     other builder) sites, designers sometimes save header/footer drafts
     as real WP pages — those leak into the Pages tab and visually
     duplicate the Globals tab. Match is case-insensitive and exact
     (after trimming) so legit titles like "Header Photography" or
     "Footer Avenue" survive the filter. Posts aren't filtered — a blog
     post legitimately titled "Header" is real content, not a global. */
  const globalTitleSet = new Set([
    'header', 'site header',
    'footer', 'site footer',
    'sidebar', 'site sidebar',
    'navigation', 'nav',
  ]);
  /* "menu" is deliberately NOT here: restaurant/bakery sites have a real
     content page titled "Menu" and it must show in the picker. */
  const filtered = pages.filter((p) => !globalTitleSet.has(p.title.trim().toLowerCase()));
  const all = [...filtered, ...posts];
  all.sort((a, b) => b.modified - a.modified);
  /* Only BOTH failing counts as a failed fetch. One kind erroring while the
     other answers is a partial list, not a dead API — and a partial list is
     still worth showing. */
  lastFetchFailed = failures >= 2;
  return all;
}

/** Fill the cache in the background (app boot) so the first Preview / Pages
 *  view doesn't wait on it. No-op when cached or already fetching. */
export function preloadSitePages(): void {
  if (cache || inflight) return;
  inflight = fetchAll().then((items) => {
    cache = items;
    notifyAll();
    return items;
  }).finally(() => {
    inflight = null;
  });
}

/** Re-fetch the shared list. Reuses an in-flight fetch so several callers
 *  (picker open, Site tree open, window focus, run completion) don't stampede. */
export async function refreshSitePages(): Promise<void> {
  if (!inflight) {
    inflight = fetchAll().then((items) => {
      cache = items;
      notifyAll();
      return items;
    }).finally(() => {
      inflight = null;
    });
  }
  await inflight;
}

export function useSitePages(): {
  pages: SitePage[];
  loading: boolean;
  /** The last fetch could not read the site at all — NOT "the site is empty". */
  error: boolean;
  refresh: () => Promise<void>;
} {
  /* Subscribe to the shared cache via a counter — every notifyAll() bumps
     it, which forces all consumers to re-read `cache` on the next render. */
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  React.useEffect(() => {
    listeners.add(force);
    return () => { listeners.delete(force); };
  }, []);

  /* Force a re-fetch and update the cache. Used when the page-picker
     dropdown opens so newly-created pages show up without a hard reload. */
  const refresh = React.useCallback(refreshSitePages, []);

  /* First-mount fetch — populates the cache if no other consumer has yet. */
  React.useEffect(preloadSitePages, []);

  return {
    pages: cache ?? [],
    loading: cache == null,
    error: cache != null && lastFetchFailed,
    refresh,
  };
}
