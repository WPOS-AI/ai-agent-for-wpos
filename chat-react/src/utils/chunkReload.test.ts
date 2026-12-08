/**
 * A tab left open across a plugin update requests chunk hashes that no longer
 * exist. The page must reload once to pick up the new build, and must not
 * reload again if the chunk is still missing afterwards (that would loop).
 */
import { describe, expect, it, vi } from 'vitest';
import { installChunkReload, RELOAD_KEY, RELOAD_WINDOW_MS, shouldReloadForChunkError } from './chunkReload';

function fakeWindow(stored: string | null) {
  const target = new EventTarget();
  const store = new Map<string, string>(stored === null ? [] : [[RELOAD_KEY, stored]]);
  const reload = vi.fn();
  const win = Object.assign(target, {
    sessionStorage: {
      getItem: (k: string) => store.get(k) ?? null,
      setItem: (k: string, v: string) => { store.set(k, v); },
    },
    location: { reload },
  }) as unknown as Window;
  const fire = () => {
    const e = new Event('vite:preloadError', { cancelable: true });
    win.dispatchEvent(e);
    return e.defaultPrevented;
  };
  return { win, reload, store, fire };
}

describe('reload on a failed lazy chunk', () => {
  it('reloads the first time, and records when', () => {
    const { win, reload, store, fire } = fakeWindow(null);
    installChunkReload(win, () => 1_000_000);
    expect(fire(), 'the error should be handled, not thrown').toBe(true);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(store.get(RELOAD_KEY)).toBe('1000000');
  });

  it('does not reload again right after a reload (no loop); the error surfaces instead', () => {
    const now = 1_000_000;
    const { win, reload, fire } = fakeWindow(String(now - 5_000));
    installChunkReload(win, () => now);
    expect(fire(), 'the error must reach the error boundary').toBe(false);
    expect(reload).not.toHaveBeenCalled();
  });

  it('reloads again once the window has passed', () => {
    expect(shouldReloadForChunkError(0, 5)).toBe(true);
    expect(shouldReloadForChunkError(100, 100 + RELOAD_WINDOW_MS - 1)).toBe(false);
    expect(shouldReloadForChunkError(100, 100 + RELOAD_WINDOW_MS)).toBe(true);
  });
});
