import * as React from 'react';
import { skillsApi, type SkillListEntry, type SkillDetail } from '../services/skillsApi';
import { readCache, writeCache, dropCache, dropByPrefix, hydrateMap } from '../services/skillCacheStore';
import { t as translate } from '../i18n';

/**
 * Shared skills cache + subscription hook.
 *
 * Wraps skillsApi.list() and skillsApi.get() with a module-level cache
 * so re-mounting SkillsCatalogPanel (e.g. when the user switches tabs
 * and comes back) doesn't refetch the list, and re-opening a skill tab
 * doesn't refetch its SKILL.md body. Mirrors the useSitePages pattern.
 *
 * Mutating calls (create / duplicate / delete) refresh the list cache
 * and invalidate the matching detail entries so the next subscriber
 * read gets fresh data.
 */

/* Seed from sessionStorage so a page reload reuses the previous session's
   reads instead of re-fetching on first skill open (best-effort; falls back
   to network when storage is empty/expired/unavailable). */
/* An EMPTY list is never trusted as a cache hit. The backend lists the site
   workspace's .claude/skills, and the built-ins are only copied there when a
   chat session is first created, so a list fetched before that (the landing
   composer on a fresh site) is legitimately []. Pinning that [] as "loaded"
   left the skill picker on "No skills yet." until a create/delete forced a
   refetch. */
const seededList = readCache<SkillListEntry[]>('list');
let listCache: SkillListEntry[] | null = seededList && seededList.length > 0 ? seededList : null;
let listSeededFromStorage = listCache !== null;
let listInflight: Promise<SkillListEntry[]> | null = null;

const detailCache = new Map<string, SkillDetail>();
hydrateMap('detail:', detailCache);
const detailInflight = new Map<string, Promise<SkillDetail>>();

const listeners = new Set<() => void>();
function notifyAll() {
  for (const l of listeners) l();
}

async function fetchList(): Promise<SkillListEntry[]> {
  const res = await skillsApi.list();
  return res.skills || [];
}

/** Persist a fetched list — but never an empty one, which only means the
 *  workspace hasn't had its built-ins installed yet (see listCache above). */
function persistList(items: SkillListEntry[]) {
  if (items.length > 0) writeCache('list', items);
  else dropCache('list');
}

async function fetchDetail(name: string): Promise<SkillDetail> {
  return skillsApi.get(name);
}

/* ── List cache API ── */

/** Force a re-fetch + cache update. Coalesces concurrent callers via
 *  inflight so a stampede only hits the backend once. */
async function refreshList(): Promise<SkillListEntry[]> {
  if (!listInflight) {
    listInflight = fetchList()
      .then((items) => {
        listCache = items;
        persistList(items);
        notifyAll();
        return items;
      })
      .finally(() => { listInflight = null; });
  }
  return listInflight;
}

/* ── Detail cache API ── */

async function refreshDetail(name: string): Promise<SkillDetail> {
  /* Drop any stale cached copy so subscribers re-read the new value. */
  detailCache.delete(name);
  let inflight = detailInflight.get(name);
  if (!inflight) {
    inflight = fetchDetail(name)
      .then((d) => {
        detailCache.set(name, d);
        writeCache('detail:' + name, d);
        notifyAll();
        return d;
      })
      .finally(() => { detailInflight.delete(name); });
    detailInflight.set(name, inflight);
  }
  return inflight;
}

/** Invalidate the cached detail (next read re-fetches). Used after
 *  delete / duplicate so a re-open of the tab shows the right state. */
function invalidateDetail(name: string) {
  detailCache.delete(name);
  detailInflight.delete(name);
  dropCache('detail:' + name);
}

/* ── Hook ── */

export interface UseSkills {
  /** Cached list of skills. `null` only on the very first render before
   *  the initial fetch resolves. */
  skills: SkillListEntry[] | null;
  /** True while the FIRST fetch is in flight (no cache yet). Later
   *  refreshes don't flip this back to true. */
  loading: boolean;
  /** True while a background re-fetch runs over an already-shown list. */
  refreshing: boolean;
  /** Last fetch error, if any. Cleared on successful refresh. */
  error: string | null;
  /** Manually re-fetch the list (e.g. after create / duplicate / delete). */
  refresh: () => Promise<void>;
}

export function useSkills(): UseSkills {
  /* Bump on every notifyAll() so subscribers re-read the module cache. */
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  const [error, setError] = React.useState<string | null>(null);
  const [loading, setLoading] = React.useState<boolean>(listCache === null);
  const [refreshing, setRefreshing] = React.useState(false);

  React.useEffect(() => {
    listeners.add(force);
    return () => { listeners.delete(force); };
  }, []);

  React.useEffect(() => {
    if (listCache !== null) {
      setLoading(false);
      /* Stale-while-revalidate: the cached list renders at once, then every
         mount re-reads it. A skill added any other way (the agent in chat,
         another tab, the dashboard) never invalidates this module cache, so
         without it the new skill stayed hidden until the tab closed. Inflight
         coalescing in refreshList keeps simultaneous mounts to one request. */
      listSeededFromStorage = false;
      setRefreshing(true);
      refreshList()
        .catch(() => { /* keep the cached list */ })
        .finally(() => setRefreshing(false));
      return;
    }
    if (!listInflight) {
      listInflight = fetchList()
        .then((items) => {
          listCache = items;
          persistList(items);
          setError(null);
          notifyAll();
          return items;
        })
        .catch((e: unknown) => {
          const msg = e instanceof Error ? e.message : translate('errors.skills.loadList');
          setError(msg);
          /* Still cache an empty list so we don't loop refetch on every
             mount when the backend is unreachable. The user can hit the
             refresh path explicitly. */
          listCache = [];
          notifyAll();
          return [];
        })
        .finally(() => { listInflight = null; });
    }
    listInflight.finally(() => setLoading(false));
  }, []);

  const refresh = React.useCallback(async () => {
    setRefreshing(true);
    try {
      await refreshList();
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : translate('errors.skills.loadList'));
    } finally {
      setRefreshing(false);
    }
  }, []);

  return { skills: listCache, loading, refreshing, error, refresh };
}

/* ── Per-skill detail hook ── */

export interface UseSkillDetail {
  detail: SkillDetail | null;
  loading: boolean;
  error: string | null;
  refresh: () => Promise<void>;
}

export function useSkillDetail(name: string | null): UseSkillDetail {
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  const [error, setError] = React.useState<string | null>(null);
  const [loading, setLoading] = React.useState<boolean>(
    name !== null && !detailCache.has(name),
  );

  React.useEffect(() => {
    listeners.add(force);
    return () => { listeners.delete(force); };
  }, []);

  React.useEffect(() => {
    if (!name) {
      setLoading(false);
      return;
    }
    /* Cache hit — no fetch needed. */
    if (detailCache.has(name)) {
      setLoading(false);
      setError(null);
      return;
    }
    setLoading(true);
    let cancelled = false;
    let inflight = detailInflight.get(name);
    if (!inflight) {
      inflight = fetchDetail(name)
        .then((d) => {
          detailCache.set(name, d);
          notifyAll();
          return d;
        })
        .finally(() => { detailInflight.delete(name); });
      detailInflight.set(name, inflight);
    }
    inflight
      .then(() => { if (!cancelled) setError(null); })
      .catch((e: unknown) => {
        if (!cancelled) setError(e instanceof Error ? e.message : translate('errors.skills.loadOne'));
      })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [name]);

  const refresh = React.useCallback(async () => {
    if (!name) return;
    try {
      await refreshDetail(name);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : translate('errors.skills.loadOne'));
    }
  }, [name]);

  return {
    detail: name ? (detailCache.get(name) ?? null) : null,
    loading,
    error,
    refresh,
  };
}

/* ── Mutation helpers that invalidate cache slices ── */

/** Create a new skill. Refreshes the list cache afterwards. */
export async function createSkill(name: string, body: string) {
  const created = await skillsApi.create(name, body);
  await refreshList();
  return created;
}

/** Duplicate a skill. Refreshes the list cache afterwards. */
export async function duplicateSkill(name: string) {
  const created = await skillsApi.duplicate(name);
  await refreshList();
  return created;
}

/** Delete a skill. Drops the detail + file caches and refreshes the list. */
export async function deleteSkill(name: string) {
  await skillsApi.delete(name);
  invalidateDetail(name);
  /* Drop the deleted skill's persisted file list + file bodies (written by
     SkillViewerPanel) so a reload doesn't resurrect a removed skill. */
  dropCache('files:' + name);
  dropByPrefix('file:' + name + '::');
  await refreshList();
}
