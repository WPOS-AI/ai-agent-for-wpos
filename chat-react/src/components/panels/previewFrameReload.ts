/**
 * Reloading the page preview WITHOUT remounting its iframe.
 *
 * A post-edit refresh of the page already on screen used to remount the
 * iframe (its React key carried the reloadKey). A fresh <iframe> starts as an
 * empty white document and stays white until the new page paints — on a slow
 * trial host that is seconds of blank preview. And since no loader covers a
 * same-page refresh, the new document's first paint showed WordPress's admin
 * bar until the `load` event (after every image) finally pruned it.
 *
 * Navigating the EXISTING frame instead keeps the old page painted until the
 * new one is ready (the browser holds the last frame across a same-origin
 * navigation), so the change just appears.
 *
 * Better still is not reloading at all: softRefreshFrame swaps only what
 * changed, and a reload is the fallback when it can't.
 */

/** Same page, ignoring the fragment and a trailing slash. */
export function samePreviewPage(a: string, b: string): boolean {
  const norm = (u: string) => u.split('#')[0].replace(/\/+$/, '');
  return norm(a) === norm(b);
}

/* How long the bridge may take to fetch the page and swap what changed before
   the preview is reloaded instead. A frame that navigated away never answers. */
export const SOFT_REFRESH_TIMEOUT_MS = 12000;

export interface SoftRefreshResult {
  ok: boolean;
  reason?: string;
  /** Elements swapped in. */
  swapped?: number;
  /** Stylesheets updated. */
  styles?: number;
  /** The bridge put an "Updated" mark on what changed itself. */
  marked?: boolean;
}

let softSeq = 0;

/**
 * Refresh the page on screen WITHOUT reloading it: the inspector bridge
 * re-fetches the page and swaps in only the elements that changed (see
 * softRefresh in inspector-bridge.js), so the person keeps their scroll
 * position and the rest of the page never repaints.
 *
 * Returns null — the caller reloads right away — when the frame has no bridge
 * yet (still loading, cross-origin). The promise resolves ok:false when the
 * bridge couldn't do it cleanly; the caller reloads then too.
 */
export function softRefreshFrame(
  frame: HTMLIFrameElement | null,
  timeoutMs = SOFT_REFRESH_TIMEOUT_MS,
): Promise<SoftRefreshResult> | null {
  let win: Window | null | undefined;
  try {
    win = frame?.contentWindow;
    if (!win || !(win as Window & { __ewbInspectorBridge?: boolean }).__ewbInspectorBridge) return null;
  } catch {
    return null; // cross-origin frame
  }
  const target = win;
  const key = `soft-${Date.now()}-${++softSeq}`;
  return new Promise((resolve) => {
    let timer = 0;
    const finish = (r: SoftRefreshResult) => {
      window.removeEventListener('message', onMessage);
      window.clearTimeout(timer);
      resolve(r);
    };
    const onMessage = (e: MessageEvent) => {
      if (e.source !== target || e.data?.type !== 'ewb-inspector-soft-refreshed') return;
      if (e.data.data?.key !== key) return;
      finish(e.data.data as SoftRefreshResult);
    };
    window.addEventListener('message', onMessage);
    timer = window.setTimeout(() => finish({ ok: false, reason: 'timeout' }), timeoutMs);
    try {
      target.postMessage({ type: 'ewb-inspector-soft-refresh', data: { key } }, '*');
    } catch {
      finish({ ok: false, reason: 'detached' });
    }
  });
}

/** Ask the bridge to keep the page's current server render as the baseline a
 *  later soft refresh compares against. Harmless when there's no bridge. */
export function snapshotFrame(frame: HTMLIFrameElement | null): void {
  try {
    frame?.contentWindow?.postMessage({ type: 'ewb-inspector-snapshot' }, '*');
  } catch { /* frame torn down */ }
}

/**
 * Re-load `url` inside the existing preview frame. Reloads in place when the
 * frame already shows that page, otherwise replaces its location (no history
 * entry, like the remount it stands in for). Returns false when the frame
 * can't be driven (no window yet, still about:blank, cross-origin) — the
 * caller falls back to a remount.
 */
export function reloadFrameInPlace(frame: HTMLIFrameElement | null, url: string): boolean {
  try {
    const win = frame?.contentWindow;
    if (!win) return false;
    const live = win.location.href;
    if (!live || live === 'about:blank') return false;
    if (samePreviewPage(live, url)) win.location.reload();
    else win.location.replace(url);
    return true;
  } catch {
    return false; // cross-origin frame
  }
}
