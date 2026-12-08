import * as React from 'react';
import { REST_NS_V1 } from '../constants/legacyProtocol';

/**
 * Fetches the site's WordPress Media Library uploads via the core REST API
 * (`/wp-json/wp/v2/media`) so the Library → Media tab can show real
 * uploads in addition to chat-generated workspace artifacts. Auths with
 * the same X-WP-Nonce the rest of the plugin uses.
 *
 * Module-level cache + pub/sub so multiple consumers stay in sync without
 * re-fetching, and a `refresh()` lets the UI pull fresh data on demand
 * (e.g., after the user uploads a new image).
 */

export interface SiteMedia {
  id: number;
  title: string;
  url: string;
  thumbnailUrl: string;
  mimeType: string;
  filename: string;
  /** UNIX ms; 0 if WP didn't return a date. */
  modified: number;
  width: number;
  height: number;
  /** Bytes; 0 if WP didn't return filesize (pre-5.9 or attachment with
   *  no metadata). Surfaced as the "1.5mb" line under each filename in
   *  the Media Gallery file rows. */
  filesize: number;
  /** Original archive name this attachment was extracted from (from the
   *  `wpos_source_zip` meta), or '' — drives zip-folder grouping in the
   *  Files panel for WP-media items. */
  sourceZip: string;
}

let cache: SiteMedia[] | null = null;
let inflight: Promise<SiteMedia[]> | null = null;
const listeners = new Set<() => void>();
function notifyAll() { for (const l of listeners) l(); }

/* ── Resilient loader (shared by mount self-load, preload, refresh, and the
   post-delete re-sync). Two guards, both added to stop the Files tab from
   intermittently showing 0 / stale rows on open, delete, refresh, or after a
   zip upload:

     1. Retry-with-backoff on transient failure. `fetchAll()` returns null on
        a network error / non-2xx / 429; the panel-open and post-delete
        request bursts routinely trip the tunnel's 429 limit, and #197's
        keep-on-failure only protected an ALREADY-populated cache — a failure
        while the cache was still empty (fresh page load) was swallowed and
        never retried, so the list showed nothing. We now re-attempt before
        giving up. A real empty library returns [] (never null), so a legit
        empty result is never retried.
     2. Generation guard. A slow earlier load resolving AFTER a newer refresh
        (e.g. the refetch fired immediately after a delete) must not write its
        stale list over the fresher one and resurrect a just-deleted row —
        only the most recent load may write the cache. */
const RETRY_DELAYS_MS = [600, 1500, 3000];
let generation = 0;
function delay(ms: number): Promise<void> {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}
async function fetchAllWithRetry(): Promise<SiteMedia[] | null> {
  for (let attempt = 0; ; attempt++) {
    const items = await fetchAll();
    if (items !== null) return items;
    if (attempt >= RETRY_DELAYS_MS.length) return null;
    await delay(RETRY_DELAYS_MS[attempt]);
  }
}
function startLoad(): Promise<SiteMedia[]> {
  const gen = ++generation;
  const p = fetchAllWithRetry().then((items) => {
    if (items !== null && gen === generation) {
      cache = items;
      notifyAll();
    }
    return cache ?? [];
  }).finally(() => {
    // Only the latest load owns `inflight` — a superseded one must not null
    // out the newer request's promise.
    if (gen === generation) inflight = null;
  });
  inflight = p;
  return p;
}

function getRestBase(): string | null {
  const cfg = window.wposConfig ?? window.wpchatNext;
  if (!cfg?.restUrl) return null;
  return cfg.restUrl.replace(/\/wp-json\/.*$/, '/wp-json');
}

function getNonce(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return cfg?.nonce || '';
}

interface MediaRaw {
  id: number;
  title?: { rendered?: string };
  source_url?: string;
  mime_type?: string;
  modified_gmt?: string;
  media_details?: {
    width?: number;
    height?: number;
    filesize?: number;
    sizes?: {
      thumbnail?: { source_url?: string };
      medium?: { source_url?: string };
      medium_large?: { source_url?: string };
    };
    file?: string;
  };
  meta?: { wpos_source_zip?: string } | unknown[];
}

function decodeEntities(s: string): string {
  if (!s) return '';
  if (typeof document !== 'undefined') {
    const ta = document.createElement('textarea');
    ta.innerHTML = s;
    return ta.value;
  }
  return s;
}

/**
 * Returns the media list, or `null` to signal the fetch FAILED (network error,
 * non-2xx, or rate-limit 429) as distinct from a successful empty library.
 * Callers must not overwrite a populated cache with a `null` result — that's
 * what made Docs/media files "disappear" when opening the folder tripped a
 * 429 (#197).
 */
async function fetchAll(): Promise<SiteMedia[] | null> {
  const base = getRestBase();
  if (!base) return null;
  try {
    const res = await fetch(`${base}/wp/v2/media?per_page=100&_fields=id,title,source_url,mime_type,modified_gmt,media_details,meta.wpos_source_zip`, {
      headers: { 'X-WP-Nonce': getNonce() },
      credentials: 'same-origin',
    });
    if (!res.ok) return null;
    const raw: MediaRaw[] = await res.json();
    return raw
      .filter((r) => !!r.source_url)
      .map((r): SiteMedia => {
        const sizes = r.media_details?.sizes ?? {};
        const thumbnailUrl =
          sizes.medium?.source_url ||
          sizes.medium_large?.source_url ||
          sizes.thumbnail?.source_url ||
          r.source_url ||
          '';
        const file = r.media_details?.file ?? '';
        const filename = file.split('/').pop() || (r.source_url || '').split('/').pop() || '';
        return {
          id: r.id,
          title: decodeEntities(r.title?.rendered ?? '') || filename || `Media ${r.id}`,
          url: r.source_url ?? '',
          thumbnailUrl,
          mimeType: r.mime_type ?? '',
          filename,
          modified: r.modified_gmt ? Date.parse(`${r.modified_gmt}Z`) || 0 : 0,
          width: r.media_details?.width ?? 0,
          height: r.media_details?.height ?? 0,
          filesize: r.media_details?.filesize ?? 0,
          sourceZip: (r.meta && !Array.isArray(r.meta) ? r.meta.wpos_source_zip : '') || '',
        };
      })
      .sort((a, b) => b.modified - a.modified);
  } catch {
    return null;
  }
}

/**
 * Fire-and-forget warm-up. Safe to call from app boot — populates the
 * module cache once so the Files tab opens with media rows already loaded
 * instead of firing `media?per_page=100` at runtime on open (#197). No-op
 * if a fetch already ran or is in flight; failures are silent (the panel's
 * own mount effect will retry and surface errors).
 */
export function preloadSiteMedia(): void {
  if (cache || inflight) return;
  // Swallow rejections so an early 429/network error at boot doesn't surface
  // as an unhandled promise; the cache simply stays empty for the mount load.
  void startLoad().catch(() => {});
}

/**
 * Synchronous, non-reactive peek at the current Media Library cache (the 100
 * most-recent attachments loaded by `preloadSiteMedia`/the Files panel/any
 * `refreshSiteMedia`). Returns `[]` when nothing's loaded yet. Used by the
 * composer's drop handler to recognize a re-dropped file that WP already holds
 * under a renamed name (e.g. `photo-1.jpg`) WITHOUT subscribing ChatInput to
 * media updates — it just reads whatever's warm at drop time.
 */
export function peekSiteMedia(): SiteMedia[] {
  return cache ?? [];
}

/**
 * Awaitable "make sure the Media Library cache is populated" — returns the
 * cached list immediately if warm, joins an in-flight load, else kicks off a
 * fresh one and awaits it. The composer's drop handler uses this so a
 * re-dropped file is recognized as already-in-library on the FIRST drop even
 * when the Files panel was never opened (cold cache) — without it the dedupe
 * silently no-ops and WordPress mints a "-1" copy.
 */
export function ensureSiteMediaLoaded(): Promise<SiteMedia[]> {
  if (cache) return Promise.resolve(cache);
  if (inflight) return inflight;
  return startLoad();
}

/**
 * Force a fresh Media Library load from OUTSIDE the hook and notify every
 * mounted `useSiteMedia` subscriber (i.e. the Files panel). Used by the chat
 * composer after a media file is uploaded straight to WP media, so the new
 * attachment appears in the Files tab immediately without a page reload.
 * Fire-and-forget; failures are swallowed (the panel's own retry covers them).
 */
export function refreshSiteMedia(): void {
  void startLoad().catch(() => {});
}

/**
 * Ask the plugin which of the given filenames already exist in the WP Media
 * Library, via `wpcursor/v1/media/exists` (Api::mediaExists). Used by the
 * chat composer to reject a re-upload of a file that's already present. We
 * can't answer this from the module cache alone — it only holds the 100
 * most-recent media items — so the server does the authoritative lookup.
 *
 * Returns the subset of the INPUT strings (by exact identity) that exist.
 * Fails OPEN: on any network/permission error it returns an empty set so a
 * transient hiccup never blocks a legitimate upload.
 */
/** Details of a Media Library file that matches an uploaded filename — enough
 *  for the composer to attach the existing hosted copy without re-uploading.
 *  `url` may be empty on older plugin builds that only returned names. */
export interface MediaMatch {
  id: number;
  url: string;
  mime: string;
  size: number;
}

export async function checkMediaExists(filenames: string[]): Promise<Map<string, MediaMatch>> {
  const found = new Map<string, MediaMatch>();
  const base = getRestBase();
  if (!base || filenames.length === 0) return found;
  try {
    const res = await fetch(`${base}/${REST_NS_V1}/media/exists`, {
      method: 'POST',
      headers: { 'X-WP-Nonce': getNonce(), 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ filenames }),
    });
    if (!res.ok) return found;
    const data: {
      existing?: string[];
      matches?: Array<{ name: string; id: number; url: string; mime: string; size: number }>;
    } = await res.json();
    (data.matches ?? []).forEach((m) => {
      if (m && m.name && !found.has(m.name)) {
        found.set(m.name, { id: m.id, url: m.url ?? '', mime: m.mime ?? '', size: m.size ?? 0 });
      }
    });
    // Back-compat: older builds sent only `existing` names with no details.
    // Register them with an empty URL so the caller can still skip + notify
    // (it can't attach a hosted copy without the URL).
    if (!data.matches?.length) {
      (data.existing ?? []).forEach((name) => {
        if (!found.has(name)) found.set(name, { id: 0, url: '', mime: '', size: 0 });
      });
    }
  } catch {
    /* Fail open — leave the map empty so uploads proceed. */
  }
  return found;
}

async function deleteMedia(id: number): Promise<boolean> {
  const base = getRestBase();
  if (!base) return false;
  try {
    /* `force=true` permanently deletes; without it, WP moves the
       attachment to trash which still shows up in /wp/v2/media. */
    const res = await fetch(`${base}/wp/v2/media/${id}?force=true`, {
      method: 'DELETE',
      headers: { 'X-WP-Nonce': getNonce() },
      credentials: 'same-origin',
    });
    return res.ok;
  } catch {
    return false;
  }
}

/**
 * Delete several media items in ONE HTTP request via the plugin's own
 * `wpcursor/v1/media/bulk-delete` route (Api::bulkDeleteMedia). WP core's
 * generic Batch Requests endpoint (`/batch/v1`, core since 5.6) can't be
 * used for this — `/wp/v2/media/:id` doesn't opt into `allow_batch`, so a
 * batch request against it 400s ("rest_batch_not_allowed") for every
 * sub-request. The plugin route does the equivalent loop server-side
 * instead. Bulk-deleting N files previously fired N separate
 * `DELETE /wp/v2/media/:id` calls; this collapses them into one POST.
 * Returns the subset of ids that actually succeeded, so a partial failure
 * doesn't get reported as if everything succeeded.
 */
async function deleteMediaBatch(ids: number[]): Promise<Set<number>> {
  const base = getRestBase();
  const succeeded = new Set<number>();
  if (!base || ids.length === 0) return succeeded;
  try {
    const res = await fetch(`${base}/${REST_NS_V1}/media/bulk-delete`, {
      method: 'POST',
      headers: { 'X-WP-Nonce': getNonce(), 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ ids }),
    });
    if (!res.ok) return succeeded;
    const data: { deleted?: number[] } = await res.json();
    (data.deleted ?? []).forEach((id) => succeeded.add(id));
  } catch {
    /* Falls through to the empty set — caller treats every id as failed
       and leaves those rows in place rather than assuming success. */
  }
  return succeeded;
}

export function useSiteMedia(): {
  media: SiteMedia[];
  loading: boolean;
  refresh: () => Promise<void>;
  /** Permanently delete a media item by id, update the local cache,
   *  and notify subscribers. Returns `true` on success. */
  remove: (id: number) => Promise<boolean>;
  /** Bulk-delete via ONE `/batch/v1` request instead of N separate
   *  `DELETE /wp/v2/media/:id` calls. Returns the ids that actually
   *  succeeded — the rest stay in `media` so a partial failure doesn't
   *  silently disappear rows that are still on the server. */
  removeMultiple: (ids: number[]) => Promise<Set<number>>;
} {
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  React.useEffect(() => {
    listeners.add(force);
    return () => { listeners.delete(force); };
  }, []);

  const refresh = React.useCallback(async () => {
    /* Always start a FRESH load (new generation) rather than reusing any
       recently-resolved request — a delete mutates the cache optimistically
       below, and an explicit refresh() must re-sync against the server. The
       generation guard in startLoad() makes this safe against a slower older
       load clobbering the result, and retry-on-failure keeps the grid from
       blanking on a transient 429 (#197). */
    await startLoad();
  }, []);

  const remove = React.useCallback(async (id: number) => {
    const ok = await deleteMedia(id);
    if (ok && cache) {
      cache = cache.filter((m) => m.id !== id);
      notifyAll();
    }
    return ok;
  }, []);

  const removeMultiple = React.useCallback(async (ids: number[]) => {
    if (ids.length === 0) return new Set<number>();
    // A single id doesn't need the batch endpoint at all.
    if (ids.length === 1) {
      const ok = await deleteMedia(ids[0]);
      if (ok && cache) {
        cache = cache.filter((m) => m.id !== ids[0]);
        notifyAll();
      }
      return ok ? new Set(ids) : new Set<number>();
    }
    const succeeded = await deleteMediaBatch(ids);
    if (succeeded.size > 0 && cache) {
      cache = cache.filter((m) => !succeeded.has(m.id));
      notifyAll();
    }
    return succeeded;
  }, []);

  React.useEffect(() => {
    if (cache) return;
    if (!inflight) void startLoad();
  }, []);

  return { media: cache ?? [], loading: cache == null, refresh, remove, removeMultiple };
}
