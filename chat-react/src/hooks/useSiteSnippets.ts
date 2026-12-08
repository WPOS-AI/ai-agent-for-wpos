import * as React from 'react';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * Fetches the site's code snippets via the plugin's REST endpoint
 * (`/wp-json/wpcursor-ewb/v2/snippets`) for the SiteTreePanel's Snippets
 * group. Snippets are stored in a custom `wp_wpos_snippets` table
 * (not as posts) so they don't appear in the core `/wp/v2/*` endpoints.
 *
 * Same shared-cache + pub/sub pattern as useSitePages: one in-flight
 * fetch per page load; subsequent consumers re-render off the cache.
 */

export interface SiteSnippet {
  id: number;
  title: string;
  language: 'php' | 'javascript' | 'css';
  isActive: boolean;
  /** Admin URL pointing at the snippet edit screen — used as the iframe
   *  src so clicking a snippet row still surfaces *something* (the live
   *  editor view). Snippets have no public-facing URL of their own. */
  url: string;
  modified: number;
}

let cache: SiteSnippet[] | null = null;
let inflight: Promise<SiteSnippet[]> | null = null;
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
function getAdminBase(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  const rest = cfg?.restUrl || '';
  return rest.replace(/\/wp-json\/.*$/, '/wp-admin');
}

async function fetchAll(): Promise<SiteSnippet[]> {
  const base = getRestBase();
  if (!base) return [];
  try {
    const res = await fetch(`${base}/${REST_NS_EWB_V2}/snippets`, {
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': getNonce(),
      },
      credentials: 'same-origin',
    });
    if (!res.ok) return [];
    const json = await res.json() as { snippets?: Array<{
      id: number;
      title?: string;
      language?: string;
      is_active?: number | boolean;
      modified_at?: string;
      updated_at?: string;
    }> };
    const raw = Array.isArray(json.snippets) ? json.snippets : [];
    const adminBase = getAdminBase();
    return raw.map((s) => {
      const modIso = s.modified_at || s.updated_at || '';
      return {
        id: s.id,
        title: s.title || `Snippet #${s.id}`,
        language: ((s.language as 'php' | 'javascript' | 'css') || 'php'),
        isActive: Boolean(s.is_active),
        url: `${adminBase}/admin.php?page=wpos-snippet-edit&id=${s.id}`,
        modified: modIso ? Date.parse(modIso) || 0 : 0,
      };
    });
  } catch {
    return [];
  }
}

/** Re-fetch the snippet list — one created or deleted since page load. */
export function refreshSiteSnippets(): void {
  if (inflight) return;
  inflight = fetchAll().then((items) => {
    cache = items;
    inflight = null;
    notifyAll();
    return items;
  });
}

/** Fill the cache in the background (app boot) so the first tab that needs
 *  it doesn't wait on it. No-op when cached or already fetching. */
export function preloadSiteSnippets(): void {
  if (cache !== null || inflight) return;
  inflight = fetchAll().then((items) => {
    cache = items;
    inflight = null;
    notifyAll();
    return items;
  });
}

export function useSiteSnippets(): { snippets: SiteSnippet[]; loading: boolean } {
  const [, force] = React.useState(0);
  const subscribe = React.useCallback(() => {
    const l = () => force((n) => n + 1);
    listeners.add(l);
    return () => { listeners.delete(l); };
  }, []);
  React.useEffect(subscribe, [subscribe]);

  React.useEffect(preloadSiteSnippets, []);

  return { snippets: cache ?? [], loading: cache === null };
}
