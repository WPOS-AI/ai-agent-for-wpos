import { useSyncExternalStore } from 'react';

/*
 * Which "What's new" announcements this WordPress user has seen or closed.
 *
 * Starts from the page config (ReactChatPage prints the user's state, so the
 * first paint already knows) and saves every change to the plugin's
 * /announcements route, which keeps it in user meta: closed once, closed on
 * every browser and device. Changes apply on screen at once; a failed save
 * only means it may show again on the next page load.
 */

export interface AnnouncementState { seen: string[]; closed: string[] }

type Cfg = { restUrl?: string; nonce?: string; announcements?: string };
const cfg = (): Cfg | undefined =>
  (window as unknown as { wposConfig?: Cfg; wpchatNext?: Cfg }).wposConfig
  ?? (window as unknown as { wpchatNext?: Cfg }).wpchatNext;

const ids = (v: unknown): string[] => (Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string') : []);

function fromConfig(): AnnouncementState {
  try {
    const parsed = JSON.parse(cfg()?.announcements || '{}');
    return { seen: ids(parsed?.seen), closed: ids(parsed?.closed) };
  } catch {
    return { seen: [], closed: [] };
  }
}

let state: AnnouncementState | null = null;
const listeners = new Set<() => void>();
const get = (): AnnouncementState => (state ??= fromConfig());

/** Applies the change on screen; returns the ids that actually changed. */
function apply(ids: string[], action: 'seen' | 'closed'): string[] {
  const s = get();
  const changed = ids.filter((id, n) => ids.indexOf(id) === n
    && (!s.seen.includes(id) || (action === 'closed' && !s.closed.includes(id))));
  if (!changed.length) return changed;
  state = {
    seen: [...s.seen, ...changed.filter(id => !s.seen.includes(id))],
    closed: action === 'closed' ? [...s.closed, ...changed.filter(id => !s.closed.includes(id))] : s.closed,
  };
  for (const fn of listeners) fn();
  return changed;
}

// One request per action, however many announcements it covers: one each
// raced on the server, and two first writes made two rows for one user.
async function save(ids: string[], action: 'seen' | 'closed') {
  const c = cfg();
  if (!c?.restUrl) return;
  try {
    await fetch(`${c.restUrl.replace(/\/$/, '')}/announcements`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', ...(c.nonce ? { 'X-WP-Nonce': c.nonce } : {}) },
      body: JSON.stringify({ ids, action }),
    });
  } catch {
    /* Shown again next load at worst; never worth interrupting the user. */
  }
}

export const announcementsStore = {
  get,
  subscribe(fn: () => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
  /** Shown in full and put away (the modal's X or Got it). */
  markSeen(ids: string[]) { const c = apply(ids, 'seen'); if (c.length) void save(c, 'seen'); },
  /** Done with them (the banner's X): nothing more until new content. */
  markClosed(ids: string[]) { const c = apply(ids, 'closed'); if (c.length) void save(c, 'closed'); },
  /** Tests only. */
  reset(next?: AnnouncementState) { state = next ?? null; listeners.clear(); },
};

export function useAnnouncementState(): AnnouncementState {
  return useSyncExternalStore(announcementsStore.subscribe, get, get);
}
