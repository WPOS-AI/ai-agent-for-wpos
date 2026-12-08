import { useEffect, useSyncExternalStore } from 'react';
import type { Announcement } from '../constants/announcements';

/*
 * The "What's new" announcements, as managed in the WPOS admin portal
 * ("Features") and served by the backend.
 *
 * The page config carries the plugin's last good copy (ReactChatPage, so the
 * first paint never waits on the network); one refresh per page load then asks
 * the plugin's /announcements/feed route, which fetches the backend feed
 * server-side with the license key and caches it. A failed refresh keeps what
 * is on screen.
 */

type Cfg = { restUrl?: string; nonce?: string; announcementsFeed?: string };
const cfg = (): Cfg | undefined =>
  (window as unknown as { wposConfig?: Cfg; wpchatNext?: Cfg }).wposConfig
  ?? (window as unknown as { wpchatNext?: Cfg }).wpchatNext;

const str = (v: unknown): v is string => typeof v === 'string' && v.trim() !== '';

/** Only what the chat can show; the plugin already cleaned it, this is a guard. */
function clean(list: unknown): Announcement[] {
  if (!Array.isArray(list)) return [];
  const out: Announcement[] = [];
  for (const raw of list) {
    const a = raw as Partial<Announcement> | null;
    if (!a || !str(a.id) || !str(a.title) || !str(a.body)) continue;
    const m = a.media;
    out.push({
      id: a.id,
      title: a.title,
      body: a.body,
      tagline: str(a.tagline) ? a.tagline : '',
      ...(m && (str(m.video) || str(m.poster)) ? {
        media: {
          ...(str(m.video) ? { video: m.video } : {}),
          ...(str(m.poster) ? { poster: m.poster } : {}),
          ...(m.trim && typeof m.trim.top === 'number' && typeof m.trim.bottom === 'number' ? { trim: { top: m.trim.top, bottom: m.trim.bottom } } : {}),
          ...(typeof m.aspect === 'number' ? { aspect: m.aspect } : {}),
        },
      } : {}),
    });
  }
  return out;
}

function fromConfig(): Announcement[] {
  try {
    return clean(JSON.parse(cfg()?.announcementsFeed || '[]'));
  } catch {
    return [];
  }
}

let items: Announcement[] | null = null;
let refreshed = false;
const listeners = new Set<() => void>();
const get = (): Announcement[] => (items ??= fromConfig());

function set(next: Announcement[]) {
  items = next;
  for (const fn of listeners) fn();
}

export const announcementsFeed = {
  get,
  subscribe(fn: () => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
  /** Once per page load: the plugin route fetches the backend feed (cached). */
  async refresh(): Promise<void> {
    if (refreshed) return;
    refreshed = true;
    const c = cfg();
    if (!c?.restUrl) return;
    try {
      const res = await fetch(`${c.restUrl.replace(/\/$/, '')}/announcements/feed`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(c.nonce ? { 'X-WP-Nonce': c.nonce } : {}) },
      });
      if (!res.ok) return;
      const body = await res.json() as { items?: unknown };
      if (Array.isArray(body?.items)) set(clean(body.items));
    } catch {
      /* Keep what is on screen. */
    }
  },
  /** Tests only. */
  reset(next?: Announcement[]) { items = next ?? null; refreshed = false; listeners.clear(); },
};

/** The current announcements, refreshed from the feed once per page load. */
export function useAnnouncementFeed(): Announcement[] {
  const list = useSyncExternalStore(announcementsFeed.subscribe, get, get);
  useEffect(() => { void announcementsFeed.refresh(); }, []);
  return list;
}
