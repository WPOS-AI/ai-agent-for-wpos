/**
 * Reload once when a lazy chunk fails to load.
 *
 * A tab left open across a plugin update asks for chunk hashes the update
 * deleted (the build empties its output dir), so every lazy import 404s.
 * Vite reports that as a cancelable `vite:preloadError` on window; a reload
 * picks up the new chat.js and its new chunk names.
 *
 * At most one reload per RELOAD_WINDOW_MS: if the chunk is still missing
 * right after a reload, reloading again would loop. Then the error is left
 * to surface, and ChunkErrorBoundary / the panel's own failed state show it.
 */
export const RELOAD_KEY = 'wpos_chunk_reload_at';
export const RELOAD_WINDOW_MS = 30_000;

export function shouldReloadForChunkError(lastReloadAt: number, now: number): boolean {
  return !(lastReloadAt > 0 && now - lastReloadAt < RELOAD_WINDOW_MS);
}

export function installChunkReload(win: Window = window, now: () => number = Date.now): void {
  win.addEventListener('vite:preloadError', (event) => {
    let last = 0;
    try { last = Number(win.sessionStorage.getItem(RELOAD_KEY)) || 0; } catch { /* storage blocked */ }
    const t = now();
    if (!shouldReloadForChunkError(last, t)) return;
    try { win.sessionStorage.setItem(RELOAD_KEY, String(t)); } catch { /* storage blocked */ }
    event.preventDefault();
    win.location.reload();
  });
}
