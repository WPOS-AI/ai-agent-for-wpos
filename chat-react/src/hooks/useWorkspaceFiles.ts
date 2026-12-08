import * as React from 'react';
import { workspaceApi, type WorkspaceFileNode } from '../services/api';

/**
 * Module-cached view of the agent workspace file tree
 * (`/upload/workspace-files`), mirroring useSiteMedia.
 *
 * Why this exists (#197): the Files panel used to re-fetch the workspace
 * tree on every category switch (Images → Videos → Audio → Docs), and the
 * tree is identical regardless of category — category is a pure client-side
 * filter. Those redundant fetches piled onto the WP-media + composio-catalog
 * traffic and tripped the backend's HTTP 429 rate limit, after which the
 * Docs list blanked out. Centralising the tree behind a module cache means:
 *
 *   1. One fetch per session by default — `preloadWorkspaceFiles()` warms it
 *      at app boot, and category navigation reads straight from the cache.
 *   2. In-flight dedup — concurrent consumers share a single request.
 *   3. Keep-on-failure — a failed / rate-limited refresh never clears a
 *      populated cache, so files don't disappear on a transient 429.
 *
 * A `refresh()` lets the UI pull fresh data on a *real* change signal (e.g.
 * the agent just streamed a new file into the workspace), as opposed to the
 * old behaviour of refetching on every incidental re-render.
 */

let cache: WorkspaceFileNode[] | null = null;
let inflight: Promise<WorkspaceFileNode[]> | null = null;
const listeners = new Set<() => void>();
function notifyAll() { for (const l of listeners) l(); }

/* Transient-failure retry + stale-write guard — see the matching block in
   useSiteMedia.ts for the full rationale. In short:
     1. `fetchTree()` returns null on network error / non-2xx / 429. The
        Files-tab open, post-delete re-sync, and post-zip-extract refetch all
        ride request bursts that trip the tunnel's 429 limit; keep-on-failure
        alone (#197) left an empty cache empty forever with no retry, so the
        list intermittently showed 0. We now re-attempt before giving up. A
        legit empty workspace returns [] (never null) and is never retried.
     2. Generation guard so a slow earlier load can't overwrite a fresher
        post-delete list and un-delete a row. */
const RETRY_DELAYS_MS = [600, 1500, 3000];
let generation = 0;
function delay(ms: number): Promise<void> {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}
async function fetchTreeWithRetry(): Promise<WorkspaceFileNode[] | null> {
  for (let attempt = 0; ; attempt++) {
    const tree = await fetchTree();
    if (tree !== null) return tree;
    if (attempt >= RETRY_DELAYS_MS.length) return null;
    await delay(RETRY_DELAYS_MS[attempt]);
  }
}

/**
 * Returns the workspace tree, or `null` to signal the fetch FAILED (network
 * error, non-2xx, or 429) as distinct from a successful empty workspace.
 * Hidden dotfiles are stripped here so every consumer sees the same view.
 * Callers must not overwrite a populated cache with a `null` result.
 */
async function fetchTree(): Promise<WorkspaceFileNode[] | null> {
  try {
    const result = await workspaceApi.listFiles();
    return (result.tree || []).filter((n) => !n.name.startsWith('.'));
  } catch {
    return null;
  }
}

/** Always kick off a FRESH fetch (new generation), retrying transient
 *  failures and only writing the cache if this is still the latest load. */
function startLoad(): Promise<WorkspaceFileNode[]> {
  const gen = ++generation;
  const p = fetchTreeWithRetry().then((tree) => {
    if (tree !== null && gen === generation) {
      cache = tree;
      notifyAll();
    }
    return cache ?? [];
  }).finally(() => {
    if (gen === generation) inflight = null;
  });
  inflight = p;
  return p;
}

/** Dedup entry point — reuse an in-flight load, else start one. */
function load(): Promise<WorkspaceFileNode[]> {
  return inflight ?? startLoad();
}

/**
 * Fire-and-forget warm-up. Safe to call from app boot — populates the cache
 * once so the Files → Docs folder opens with the tree already loaded instead
 * of firing `workspace-files` at runtime on open (#197). No-op if a fetch
 * already ran or is in flight; failures are silent.
 */
export function preloadWorkspaceFiles(): void {
  if (cache || inflight) return;
  void load().catch(() => {});
}

/**
 * Force a fresh fetch and notify every mounted useWorkspaceFiles() consumer,
 * bypassing the "only fetch once" cache. Call this right after something
 * outside the Files panel changes the workspace tree — e.g. ChatInput's
 * paperclip attachment upload — so a newly uploaded file (font, image,
 * whatever) shows up in the Files tab without the user having to reload the
 * page. Dedupes with any refresh already in flight, same as the hook's own
 * `refresh()`.
 */
export function invalidateWorkspaceFilesCache(): void {
  // A refresh is already running — but it may have been started BEFORE the
  // change we're being told about landed (most importantly: a zip's
  // server-side extraction finishes after the upload response returns, and
  // ChatContext fires this again on a timer to catch the extracted files).
  // Silently returning here dropped that follow-up refresh, so the freshly
  // extracted video/font/audio/doc files stayed invisible until a manual
  // panel reopen. Chain a fresh load after the in-flight one instead so the
  // post-extraction state is always picked up.
  if (inflight) {
    inflight.finally(() => { void startLoad().catch(() => {}); });
    return;
  }
  void startLoad().catch(() => {});
}

/**
 * Optimistically merge freshly-uploaded (or zip-extracted) files into the
 * cached workspace tree so they show in the Files panel IMMEDIATELY — without
 * waiting on the authoritative `/upload/workspace-files` re-fetch, which in
 * some environments is slow, rate-limited (429), or fails outright, leaving
 * non-image uploads invisible even though they're on disk.
 *
 * Nodes are added FLAT: the Files panel flattens the tree before rendering,
 * and everything downstream (category, serve URL, zip-folder grouping) is
 * derived from each node's `path` STRING, not its position in the tree, so a
 * flat node with the correct relative path behaves identically to a nested
 * one. Deduped by path against what's already cached. A later successful
 * fetch replaces the whole cache (startLoad), so these entries never linger
 * once the real listing lands — and if the fetch keeps failing, they stay,
 * which is exactly what we want.
 */
export function addWorkspaceFiles(
  files: Array<{ path: string; name: string; size?: number; mimeType?: string }>,
): void {
  if (!files.length) return;
  const existing = cache ?? [];
  const seen = new Set<string>();
  const collect = (nodes: WorkspaceFileNode[]) => {
    for (const n of nodes) {
      if (n.type === 'file') seen.add(n.path);
      if (n.children) collect(n.children);
    }
  };
  collect(existing);
  const fresh: WorkspaceFileNode[] = files
    .filter((f) => f.path && !seen.has(f.path))
    .map((f) => ({
      name: f.name,
      type: 'file' as const,
      path: f.path,
      size: f.size ?? 0,
      mimeType: f.mimeType || '',
    }));
  if (!fresh.length) return;
  cache = [...fresh, ...existing];
  notifyAll();
}

export function useWorkspaceFiles(): {
  files: WorkspaceFileNode[];
  loading: boolean;
  /** Force a re-fetch (e.g. after the agent streamed in a new file). Keeps
   *  the existing list on a failed / rate-limited fetch so the grid never
   *  blanks out on a transient 429 (#197). */
  refresh: () => Promise<void>;
} {
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  React.useEffect(() => {
    listeners.add(force);
    return () => { listeners.delete(force); };
  }, []);

  // Self-load on first mount when nothing has warmed the cache yet.
  React.useEffect(() => {
    if (cache == null && !inflight) void load();
  }, []);

  const refresh = React.useCallback(async () => {
    // Always start a FRESH load so an explicit refresh (e.g. after a delete
    // or a zip upload) re-syncs against the server instead of reusing a
    // recently-resolved request. The generation guard in startLoad() keeps a
    // slower older load from clobbering this one, and retry-on-failure keeps
    // the grid from blanking on a transient 429.
    await startLoad();
  }, []);

  return { files: cache ?? [], loading: cache == null, refresh };
}
