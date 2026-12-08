/**
 * "What's new" announcements: the shape the chat renders, and the key that
 * seen/closed state is recorded against.
 *
 * The list itself is managed in the WPOS admin portal ("Features") and comes
 * from the backend feed (services/announcementsFeed.ts). What each user has
 * seen or closed is kept against the announcement's KEY (see announcementKey):
 * its id plus a fingerprint of its content. So replacing the video, or
 * changing the text, brings a closed announcement back for everyone.
 *
 * `media.video` / `media.poster` are full https URLs from the portal (a path
 * under the plugin folder still works, see mediaUrl). Without a video the
 * modal shows a title card in the media area.
 */
export interface Announcement {
  id: string;
  /** Modal heading and banner title. */
  title: string;
  /** One or two sentences in the modal. */
  body: string;
  /** One short line under the title in the banner. */
  tagline: string;
  media?: {
    video?: string;
    poster?: string;
    /** Black bars baked into the video, as fractions of its height, cropped
     *  off in the modal. Drop it once the video is exported without bars. */
    trim?: { top: number; bottom: number };
    /** The video's width / height (default 16 / 9). */
    aspect?: number;
  };
}

/** 32-bit FNV-1a, as 8 hex characters. Stable across browsers and builds. */
function fingerprint(text: string): string {
  let h = 0x811c9dc5;
  for (let i = 0; i < text.length; i++) {
    h ^= text.charCodeAt(i);
    h = Math.imul(h, 0x01000193);
  }
  return (h >>> 0).toString(16).padStart(8, '0');
}

/**
 * What seen/closed is recorded against: `<id>-<fingerprint of the content>`.
 * A new video, poster, title or text makes a new key, so the announcement
 * shows again. Fits the plugin's id rule (lowercase, digits, dashes, ≤ 64).
 */
export function announcementKey(a: Announcement): string {
  const content = [a.title, a.body, a.tagline, a.media?.video ?? '', a.media?.poster ?? ''].join('\u0001');
  return `${a.id.slice(0, 40)}-${fingerprint(content)}`;
}

/** A media path from the list, as a URL: plugin-relative paths get the plugin URL. */
export function mediaUrl(path: string | undefined): string | undefined {
  if (!path || /^(https?:)?\/\//.test(path)) return path;
  const cfg = (window as unknown as { wposConfig?: { pluginUrl?: string }; wpchatNext?: { pluginUrl?: string } });
  const base = (cfg.wposConfig ?? cfg.wpchatNext)?.pluginUrl;
  return base ? `${base.replace(/\/$/, '')}/${path.replace(/^\//, '')}` : path;
}
