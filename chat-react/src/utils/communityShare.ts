import { dashboardOrigin } from './dashboardUrl';

/**
 * "Share to Community" from inside the plugin. The share itself happens on the WPOS dashboard (Creators), which already has the share
 * flow (showcase or template); this builds the link that opens it with the site and the page already filled in, so nobody retypes a
 * thing: `/creators/inspiration?share=1&url=<the page>&title=<its title>`. The dashboard asks them to sign in or to set up their Community profile
 * first when they need to, and keeps the prefill through that.
 *
 * Only a public http(s) address is ever sent; the title is trimmed to what the share form accepts (80 characters).
 */

export interface CommunityShareTarget {
  /** The page being shared (its public address). Falls back to the site's home when no page is known. */
  pageUrl?: string | null;
  siteUrl?: string | null;
  /** The page's title, else the site's name. */
  title?: string | null;
}

const TITLE_MAX = 80;

/** The user-app's port on a developer machine (the plugin's own backend is on :3000). */
const LOCAL_APP_PORT = 3001;
/** localhost, loopback, host.docker.internal, *.local and private LAN addresses: where a developer's own backend answers. */
const LOCAL_HOST = /^(localhost|0\.0\.0\.0|127\.\d+\.\d+\.\d+|\[?::1\]?|host\.docker\.internal|.+\.local|10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(1[6-9]|2\d|3[01])\.\d+\.\d+)$/i;

/**
 * Which dashboard the share link opens, by the environment this plugin talks to:
 *   local  (the API is on localhost / a LAN address)  -> the local user-app, on the address the browser already uses for this site (:3001)
 *   beta   (beta.api.<domain>)                        -> beta.app.<domain>
 *   dev    (dev.api.<domain>)                         -> dev.app.<domain>
 *   main   (api.wpos.ai, api.wpcursor.com)            -> https://app.wpos.ai
 * so a share from a local site never lands on production, and the Community form opens with the same login the developer already has.
 */
export function communityOrigin(apiUrl?: string | null, page: { protocol: string; hostname: string } | null = typeof window !== 'undefined' ? window.location : null): string {
  if (apiUrl) {
    try {
      const host = new URL(apiUrl).hostname;
      if (LOCAL_HOST.test(host)) {
        // The browser reaches this site as localhost (or its own name): the dashboard is reached the same way, so the session cookie matches.
        const h = page && page.hostname && LOCAL_HOST.test(page.hostname) ? page.hostname : 'localhost';
        const proto = page && page.protocol === 'https:' ? 'https:' : 'http:';
        return `${proto}//${h}:${LOCAL_APP_PORT}`;
      }
    } catch { /* not a URL: production */ }
  }
  return dashboardOrigin(apiUrl);
}

/**
 * Is this a workspace MEMBER's seat (a manager or operator added to someone else's workspace)? WPOS Community is the workspace OWNER's: a
 * member cannot browse it or share to it, and the dashboard refuses them and sends them back to My Sites. So a member is not offered a Share
 * card or a Share button that could only lead there. The role comes from the same server-rendered flag the rest of the panel uses
 * (`memberRole`; an owner has none). PRESENTATION ONLY: the dashboard decides, on its own authority, on every request.
 */
export function isMemberSeat(): boolean {
  if (typeof window === 'undefined') return false;
  const w = window as unknown as { wposConfig?: { memberRole?: string }; wpchatNext?: { memberRole?: string } };
  return !!String((w.wposConfig ?? w.wpchatNext)?.memberRole ?? '').trim();
}

function configuredApiUrl(): string | undefined {
  if (typeof window === 'undefined') return undefined;
  const w = window as unknown as { wposConfig?: { apiUrl?: string }; wpchatNext?: { apiUrl?: string } };
  return (w.wposConfig ?? w.wpchatNext)?.apiUrl;
}


function cleanUrl(raw?: string | null): string | null {
  if (!raw) return null;
  try {
    const u = new URL(raw, typeof window !== 'undefined' ? window.location.origin : undefined);
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return null;
    // Never a wp-admin / editor address: only what a visitor sees.
    if (/\/wp-(admin|login)\b/.test(u.pathname) || u.searchParams.has('elementor-preview') || u.searchParams.has('preview')) {
      u.searchParams.delete('elementor-preview'); u.searchParams.delete('preview'); u.searchParams.delete('preview_id'); u.searchParams.delete('preview_nonce');
      if (/\/wp-(admin|login)\b/.test(u.pathname)) return null;
    }
    u.hash = '';
    return u.toString();
  } catch { return null; }
}

/** The address of the share flow with this page filled in, or null when there is nothing public to share. */
export function communityShareUrl(target: CommunityShareTarget): string | null {
  const url = cleanUrl(target.pageUrl) ?? cleanUrl(target.siteUrl);
  if (!url) return null;
  const q = new URLSearchParams({ share: '1', url, from: 'plugin' });
  const title = (target.title ?? '').replace(/\s+/g, ' ').trim().slice(0, TITLE_MAX);
  if (title) q.set('title', title);
  // /creators/inspiration: the websites feed, where a shared site appears (plain /creators is the Top creators tab).
  return `${communityOrigin(configuredApiUrl())}/creators/inspiration?${q.toString()}`;
}

/** Open the share flow in a new tab. Returns false when there was nothing to share. */
export function openCommunityShare(target: CommunityShareTarget): boolean {
  const link = communityShareUrl(target);
  if (!link) return false;
  window.open(link, '_blank', 'noopener');
  return true;
}

/** The site this plugin runs on, as the share flow wants it. */
export function currentSiteTarget(): { siteUrl: string; siteName: string } {
  const cfg = typeof window !== 'undefined' ? ((window as unknown as { wposConfig?: Record<string, string>; wpchatNext?: Record<string, string> }).wposConfig
    ?? (window as unknown as { wpchatNext?: Record<string, string> }).wpchatNext) : undefined;
  return { siteUrl: cfg?.siteUrl || '', siteName: cfg?.siteName || '' };
}
