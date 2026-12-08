/**
 * The URL the Preview iframe is ACTUALLY showing when the person clicked
 * through to another page inside it (PagePreviewPanel's liveNav). The panel's
 * pagePreview state still names the page it was pointed at, so the
 * run-completion step reads this to know whether the edited page is on screen.
 */
const liveUrls = new Map<string, string>();
const liveKey = (conversationId?: string | null) => `${siteBase()}:${conversationId ?? 'home'}`;
const storageKey = (conversationId?: string | null) => conversationId ? `${LAST_URL_KEY}:${conversationId}` : LAST_URL_KEY;

export function setPreviewLiveUrl(url: string | null, conversationId?: string | null): void {
  const key = liveKey(conversationId);
  if (url) liveUrls.set(key, url);
  else liveUrls.delete(key);
  if (url) rememberPreviewUrl(url, conversationId);
}

export function getPreviewLiveUrl(conversationId?: string | null): string | null {
  return liveUrls.get(liveKey(conversationId)) ?? null;
}

/* The page last shown in the Preview, remembered across visits so the next
   time the plugin opens the preview can start loading it at once — instead of
   first waiting for the site's page list to decide what to show. Per site;
   storage can throw (private mode), which just means no head start. */
const LAST_URL_KEY = 'wpos_last_preview_url';

function siteBase(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return (cfg?.siteUrl || '').replace(/\/+$/, '');
}

function rememberPreviewUrl(url: string, conversationId?: string | null): void {
  const base = siteBase();
  if (!base || (url !== base && !url.startsWith(base + '/'))) return;
  if (/\/(wp-admin|wp-json)(\/|$)|admin-ajax\.php|wp-login\.php/.test(url)) return;
  try {
    window.localStorage.setItem(storageKey(conversationId), JSON.stringify({ site: base, url }));
  } catch { /* storage blocked */ }
}

/** The page this site's preview last showed, or null. */
export function lastPreviewUrl(conversationId?: string | null): string | null {
  const base = siteBase();
  if (!base) return null;
  try {
    const raw = window.localStorage.getItem(storageKey(conversationId));
    const v = raw ? JSON.parse(raw) as { site?: string; url?: string } : null;
    return v?.site === base && typeof v.url === 'string' ? v.url : null;
  } catch {
    return null;
  }
}
