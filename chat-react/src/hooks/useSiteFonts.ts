import React from 'react';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * Fonts Library source for the Files panel.
 *
 * Uploaded fonts live in the WordPress Fonts Library (wp_font_family /
 * wp_font_face), NOT the Media Library — so `useSiteMedia` (which reads
 * wp/v2/media) never sees them. This hook reads them from the plugin's
 * `wpcursor-ewb/v2/fonts` endpoint so the Fonts tab can list, group, and
 * delete them. Mirrors useSiteMedia's module-cache + subscriber pattern.
 */
export interface SiteFont {
  /** wp_font_face post id — the delete target. */
  id: number;
  familyId: number;
  family: string;
  slug: string;
  weight: string;
  style: string;
  url: string;
  filename: string;
  size: number;
  /** Original archive name, when the font was pulled from a zip (folder grouping). */
  sourceZip: string;
}

interface FontRaw {
  id: number;
  family_id?: number;
  family?: string;
  slug?: string;
  weight?: string;
  style?: string;
  url?: string;
  filename?: string;
  size?: number;
  source_zip?: string | null;
}

let cache: SiteFont[] | null = null;
let inflight: Promise<SiteFont[]> | null = null;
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

/** Returns the font list, or null to signal the fetch FAILED (so callers don't
 *  clobber a populated cache with an empty list on a transient error). */
async function fetchAll(): Promise<SiteFont[] | null> {
  const base = getRestBase();
  if (!base) return null;
  try {
    const res = await fetch(`${base}/${REST_NS_EWB_V2}/fonts`, {
      headers: { 'X-WP-Nonce': getNonce() },
      credentials: 'same-origin',
    });
    if (!res.ok) return null;
    const data: { fonts?: FontRaw[] } = await res.json();
    return (data.fonts ?? [])
      .filter((f) => !!f && typeof f.id === 'number')
      .map((f): SiteFont => ({
        id: f.id,
        familyId: f.family_id ?? 0,
        family: f.family ?? f.filename ?? `Font ${f.id}`,
        slug: f.slug ?? '',
        weight: f.weight ?? '400',
        style: f.style ?? 'normal',
        url: f.url ?? '',
        filename: f.filename ?? '',
        size: f.size ?? 0,
        sourceZip: f.source_zip ?? '',
      }));
  } catch {
    return null;
  }
}

const RETRY_DELAYS_MS = [600, 1500, 3000];
let generation = 0;
function delay(ms: number): Promise<void> { return new Promise((r) => window.setTimeout(r, ms)); }
async function fetchAllWithRetry(): Promise<SiteFont[] | null> {
  for (let attempt = 0; ; attempt++) {
    const items = await fetchAll();
    if (items !== null) return items;
    if (attempt >= RETRY_DELAYS_MS.length) return null;
    await delay(RETRY_DELAYS_MS[attempt]);
  }
}
function startLoad(): Promise<SiteFont[]> {
  const gen = ++generation;
  const p = fetchAllWithRetry().then((items) => {
    if (items !== null && gen === generation) { cache = items; notifyAll(); }
    return cache ?? [];
  }).finally(() => { if (gen === generation) inflight = null; });
  inflight = p;
  return p;
}

/** Force a fresh load + notify subscribers (called after a font upload). */
export function refreshSiteFonts(): void {
  void startLoad().catch(() => {});
}

/**
 * Read whatever Fonts Library list is warm in the module cache, without
 * subscribing. Mirrors `peekSiteMedia` — the chat composer's drop handler uses
 * it to recognize a re-uploaded font that already lives in the Fonts Library
 * (which is NOT the Media Library, so the media checks never catch it) and
 * attach the existing copy instead of minting a duplicate.
 */
export function peekSiteFonts(): SiteFont[] {
  return cache ?? [];
}

/**
 * Awaitable "make sure the Fonts Library cache is populated" — returns the
 * cached list if warm, joins an in-flight load, else kicks off a fresh one.
 * Lets the composer dedupe a re-dropped font on the FIRST drop even when the
 * Fonts tab was never opened (cold cache). Mirrors `ensureSiteMediaLoaded`.
 */
export function ensureSiteFontsLoaded(): Promise<SiteFont[]> {
  if (cache) return Promise.resolve(cache);
  if (inflight) return inflight;
  return startLoad();
}

async function deleteFont(id: number): Promise<boolean> {
  const base = getRestBase();
  if (!base) return false;
  try {
    const res = await fetch(`${base}/${REST_NS_EWB_V2}/fonts/${id}`, {
      method: 'DELETE',
      headers: { 'X-WP-Nonce': getNonce() },
      credentials: 'same-origin',
    });
    return res.ok;
  } catch {
    return false;
  }
}

export function useSiteFonts(): {
  fonts: SiteFont[];
  loading: boolean;
  refresh: () => Promise<void>;
  remove: (id: number) => Promise<boolean>;
} {
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  React.useEffect(() => {
    listeners.add(force);
    return () => { listeners.delete(force); };
  }, []);

  const refresh = React.useCallback(async () => { await startLoad(); }, []);

  const remove = React.useCallback(async (id: number) => {
    const ok = await deleteFont(id);
    if (ok && cache) { cache = cache.filter((f) => f.id !== id); notifyAll(); }
    return ok;
  }, []);

  React.useEffect(() => {
    if (cache) return;
    if (!inflight) void startLoad();
  }, []);

  return { fonts: cache ?? [], loading: cache == null, refresh, remove };
}
