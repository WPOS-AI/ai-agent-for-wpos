/**
 * sessionStorage-backed persistence for the skills caches.
 *
 * The in-memory Maps in `useSkills.ts` and `SkillViewerPanel.tsx` are the hot
 * path — they already make re-opening a skill within one page session free
 * (zero API calls). What they DON'T survive is a full page reload (the WP
 * admin page), because module-level memory is wiped. That's the only case
 * where opening a skill re-hit the backend "every time".
 *
 * This layer seeds those Maps from sessionStorage on load and mirrors writes
 * back, so a reload reuses the previous session's reads instead of re-fetching.
 *
 *  - sessionStorage (not localStorage): the cache is scoped to the browser
 *    tab session and clears when the tab closes — a natural freshness boundary.
 *  - TTL: bounds staleness for skills edited OUTSIDE this UI. Mutations made
 *    THROUGH the UI update both the Map and this store, so they're never stale
 *    within a session.
 *  - Best-effort: every call is wrapped in try/catch so private-mode / quota /
 *    missing-storage never breaks the app — it just falls back to network.
 */

const PREFIX = 'ewb-skills:';
const TTL_MS = 30 * 60 * 1000; // 30 minutes

interface Stamped<T> {
  v: T;
  t: number;
}

/** Read a cached value, or undefined if missing/expired/corrupt. Expired
 *  entries are pruned on read. */
export function readCache<T>(key: string): T | undefined {
  try {
    const raw = sessionStorage.getItem(PREFIX + key);
    if (!raw) return undefined;
    const e = JSON.parse(raw) as Stamped<T>;
    if (!e || typeof e.t !== 'number' || Date.now() - e.t > TTL_MS) {
      sessionStorage.removeItem(PREFIX + key);
      return undefined;
    }
    return e.v;
  } catch {
    return undefined;
  }
}

/** Persist a value with the current timestamp. No-op on failure. */
export function writeCache<T>(key: string, v: T): void {
  try {
    sessionStorage.setItem(PREFIX + key, JSON.stringify({ v, t: Date.now() }));
  } catch {
    /* private mode / quota exceeded — caching is best-effort */
  }
}

/** Remove a single cached entry. */
export function dropCache(key: string): void {
  try {
    sessionStorage.removeItem(PREFIX + key);
  } catch {
    /* ignore */
  }
}

/** Remove every cached entry whose logical key starts with `keyPrefix`
 *  (e.g. "file:my-skill::"). Used to invalidate a whole skill's files on
 *  delete. */
export function dropByPrefix(keyPrefix: string): void {
  try {
    const full = PREFIX + keyPrefix;
    const keys: string[] = [];
    for (let i = 0; i < sessionStorage.length; i++) {
      const k = sessionStorage.key(i);
      if (k && k.startsWith(full)) keys.push(k);
    }
    for (const k of keys) sessionStorage.removeItem(k);
  } catch {
    /* ignore */
  }
}

/** Seed an in-memory `Map<string, T>` from every persisted entry whose
 *  logical key starts with `keyPrefix`. The Map key is the logical key minus
 *  `keyPrefix` (so "detail:foo" → "foo"). Expired entries are skipped/pruned.
 *  Keys are collected before reading so pruning can't perturb the iteration. */
export function hydrateMap<T>(keyPrefix: string, map: Map<string, T>): void {
  try {
    const full = PREFIX + keyPrefix;
    const fullKeys: string[] = [];
    for (let i = 0; i < sessionStorage.length; i++) {
      const k = sessionStorage.key(i);
      if (k && k.startsWith(full)) fullKeys.push(k);
    }
    for (const fk of fullKeys) {
      const logicalKey = fk.slice(PREFIX.length); // e.g. "detail:foo"
      const mapKey = logicalKey.slice(keyPrefix.length); // e.g. "foo"
      const v = readCache<T>(logicalKey);
      if (v !== undefined) map.set(mapKey, v);
    }
  } catch {
    /* ignore */
  }
}
