import * as React from 'react';
import { t as translate } from '../i18n';

/**
 * Fetches the site's "Components" set for the SiteTreePanel:
 *   - Globals  → block-theme template parts (`/wp/v2/template-parts`) —
 *                Header / Footer / Sidebar partials. Source: theme files
 *                or DB overrides.
 *   - Components → user-created reusable blocks (`/wp/v2/blocks`, post type
 *                  `wp_block`). Design fragments authors embed across pages.
 *
 * Both surface under the Components group in the tree, with the `kind`
 * field distinguishing them so a future grouping/sub-section UI can split
 * them visually. Until then they render as a flat alphabetised list.
 *
 * Mirrors the auth + cache pattern in useSitePages (shared module-level
 * cache + pub/sub so multiple mount points stay in sync). One in-flight
 * Promise per page-load; subsequent consumers re-render from the cache.
 */

export interface SiteComponent {
  id: string;
  title: string;
  kind: 'global' | 'component';
  /** URL the preview iframe should load when this row is selected. Both
   *  Globals and Components point at the site homepage so the iframe
   *  renders the *theme output* (with header/footer/etc. in place) rather
   *  than the WordPress editor chrome. The actual template-part isolation
   *  (scroll to header/footer/specific block) is layered on top later. */
  url: string;
  /** Template-part slug (e.g. "footer", "header") — used to scroll the
   *  preview iframe to the right region after the home page mounts. */
  templateSlug?: string;
  /** Template-part area — fast path for `<header>` / `<footer>` lookups
   *  when the slug isn't enough. */
  area?: string;
  /** UNIX ms; 0 when WP didn't return a modified time. */
  modified: number;
}

let cache: SiteComponent[] | null = null;
let inflight: Promise<SiteComponent[]> | null = null;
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
function getHomeUrl(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  /* Prefer the explicit siteUrl; fall back to deriving from restUrl. The
     iframe needs the public, theme-rendered front end (not /wp-admin). */
  const explicit = cfg?.siteUrl;
  if (explicit) return String(explicit).replace(/\/$/, '');
  const rest = cfg?.restUrl || '';
  return rest.replace(/\/wp-json\/.*$/, '');
}

function decodeEntities(s: string): string {
  if (typeof document !== 'undefined') {
    const ta = document.createElement('textarea');
    ta.innerHTML = s;
    return ta.value;
  }
  return s;
}
function stripTags(s: string): string {
  return decodeEntities(s.replace(/<[^>]+>/g, '')).trim();
}

async function fetchBlocks(base: string, headers: HeadersInit): Promise<SiteComponent[]> {
  try {
    const res = await fetch(
      `${base}/wp/v2/blocks?per_page=100&_fields=id,title,modified_gmt&status=publish,draft,private`,
      { headers, credentials: 'same-origin' },
    );
    if (!res.ok) return [];
    const raw: Array<{ id: number; title?: { rendered?: string }; modified_gmt?: string }>
      = await res.json();
    const home = getHomeUrl();
    return raw.map((r) => ({
      id: `block:${r.id}`,
      title: stripTags(r.title?.rendered ?? '') || '(untitled block)',
      kind: 'component' as const,
      /* Preview reusable blocks by loading the site homepage in the iframe
         (theme CSS / fonts / tokens come along for free). A later isolation
         pass — same pattern as PreviewUrlDropdown — can swap in just the
         block's rendered HTML if/when that UX is needed here. */
      url: home || '/',
      modified: r.modified_gmt ? Date.parse(`${r.modified_gmt}Z`) || 0 : 0,
    }));
  } catch { return []; }
}

async function fetchTemplateParts(base: string, headers: HeadersInit): Promise<SiteComponent[]> {
  try {
    const res = await fetch(
      `${base}/wp/v2/template-parts?per_page=100&_fields=id,slug,title,area,modified_gmt`,
      { headers, credentials: 'same-origin' },
    );
    if (!res.ok) return [];
    const raw: Array<{ id: string | number; slug?: string; title?: { rendered?: string }; area?: string; modified_gmt?: string }>
      = await res.json();
    const home = getHomeUrl();
    return raw.map((r) => {
      const title = stripTags(r.title?.rendered || r.slug || String(r.id))
        || translate('notify.templatePartFallback', { id: r.id });
      return {
        id: `tpl:${r.id}`,
        title,
        kind: 'global' as const,
        /* Same homepage iframe as reusable blocks. The template-part
           specifically rendered inside that page can be scrolled-to via
           the `templateSlug` / `area` metadata if the SiteTreePanel later
           layers the same DOM-isolation pass PreviewUrlDropdown uses. */
        url: home || '/',
        templateSlug: r.slug,
        area: r.area,
        modified: r.modified_gmt ? Date.parse(`${r.modified_gmt}Z`) || 0 : 0,
      };
    });
  } catch { return []; }
}

async function fetchAll(): Promise<SiteComponent[]> {
  const base = getRestBase();
  if (!base) return [];
  const headers: HeadersInit = {
    'Content-Type': 'application/json',
    'X-WP-Nonce': getNonce(),
  };
  /* Parallel — neither endpoint depends on the other. Globals (template
     parts) come first in the merged list so the tree shows site chrome
     before user-authored blocks. Both are alphabetised within their bucket. */
  const [parts, blocks] = await Promise.all([
    fetchTemplateParts(base, headers),
    fetchBlocks(base, headers),
  ]);
  const sortByTitle = (a: SiteComponent, b: SiteComponent) =>
    a.title.localeCompare(b.title, undefined, { sensitivity: 'base' });
  return [...parts.sort(sortByTitle), ...blocks.sort(sortByTitle)];
}

/** Fill the cache in the background (app boot) so the first tab that needs
 *  it doesn't wait on it. No-op when cached or already fetching. */
export function preloadSiteComponents(): void {
  if (cache !== null || inflight) return;
  inflight = fetchAll().then((items) => {
    cache = items;
    inflight = null;
    notifyAll();
    return items;
  });
}

export function useSiteComponents(): { components: SiteComponent[]; loading: boolean } {
  const [, force] = React.useState(0);
  const subscribe = React.useCallback(() => {
    const l = () => force((n) => n + 1);
    listeners.add(l);
    return () => { listeners.delete(l); };
  }, []);
  React.useEffect(subscribe, [subscribe]);

  React.useEffect(preloadSiteComponents, []);

  return { components: cache ?? [], loading: cache === null };
}
