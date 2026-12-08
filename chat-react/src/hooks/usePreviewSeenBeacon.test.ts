import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { renderHook, act } from '@testing-library/react';
import { usePreviewSeenBeacon, resetPreviewSeenBeacon } from './usePreviewSeenBeacon';

/*
 * The "seen" half of delivered -> seen -> settled -> ask (kanban: ask for
 * feedback only after the user actually looked). Fires once per URL, after
 * an 8s dwell or a scroll, whichever comes first -- never on mount alone.
 *
 * If the backend's response carries a `prompt` (the deliverable was already
 * settled, so it asked right in this response -- see
 * deliverableFeedbackService.js's markSeen), that MUST be shown: the backend
 * already counted it against the prompt budget and the daily cap, so
 * dropping it here would waste the ask rather than just delay it.
 */

const state = {
  seenCalls: [] as unknown[],
  previewOpenedCalls: 0,
  shownPrompts: [] as unknown[],
  seenResponse: { ok: true, seen: true, prompt: null as unknown },
};

vi.mock('../services/feedbackApi', () => ({
  feedbackApi: { seen: (...a: unknown[]) => { state.seenCalls.push(a[0]); return Promise.resolve(state.seenResponse); } },
}));
vi.mock('../utils/analytics', () => ({
  analytics: { previewOpened: () => { state.previewOpenedCalls += 1; } },
}));
vi.mock('./useFeedbackPrompt', () => ({
  showFeedbackPrompt: (p: unknown) => { state.shownPrompts.push(p); },
}));

beforeEach(() => {
  state.seenCalls = [];
  state.previewOpenedCalls = 0;
  state.shownPrompts = [];
  state.seenResponse = { ok: true, seen: true, prompt: null };
  resetPreviewSeenBeacon();
  vi.useFakeTimers();
});
afterEach(() => { vi.useRealTimers(); vi.clearAllMocks(); });

describe('usePreviewSeenBeacon', () => {
  it('does not report on mount alone', () => {
    renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    expect(state.seenCalls).toEqual([]);
  });

  it('reports after the 8s dwell time', async () => {
    renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    await act(async () => { await vi.advanceTimersByTimeAsync(7999); });
    expect(state.seenCalls).toEqual([]);
    await act(async () => { await vi.advanceTimersByTimeAsync(1); });
    expect(state.seenCalls).toEqual([{ url: 'https://example.test/spring-sale' }]);
    expect(state.previewOpenedCalls).toBe(1);
  });

  it('shows the prompt the backend returns when the deliverable was already settled', async () => {
    state.seenResponse = { ok: true, seen: true, prompt: { deliverableId: 'dlv_1', promptNumber: 1 } };
    renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.shownPrompts).toEqual([{ deliverableId: 'dlv_1', promptNumber: 1 }]);
  });

  it('shows nothing when the backend returns no prompt (still unsettled, or not a deliverable at all)', async () => {
    renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.shownPrompts).toEqual([null]);
  });

  it('reports early on a scroll inside the watched window, before the dwell time', async () => {
    const { result } = renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    const listeners: Record<string, () => void> = {};
    const win = {
      addEventListener: (type: string, fn: () => void) => { listeners[type] = fn; },
      removeEventListener: () => {},
    } as unknown as Window;
    act(() => { result.current.watchScroll(win); });
    await act(async () => { await vi.advanceTimersByTimeAsync(1000); });
    expect(state.seenCalls).toEqual([]);
    await act(async () => { listeners.scroll(); await Promise.resolve(); });
    expect(state.seenCalls).toEqual([{ url: 'https://example.test/spring-sale' }]);
    // The dwell timer firing afterwards does not report a second time.
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.seenCalls).toHaveLength(1);
  });

  it('a cross-origin window (throws on addEventListener) is silently skipped -- the dwell timer still covers it', async () => {
    const { result } = renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    const hostileWin = { addEventListener: () => { throw new Error('cross-origin'); } } as unknown as Window;
    expect(() => act(() => { result.current.watchScroll(hostileWin); })).not.toThrow();
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.seenCalls).toEqual([{ url: 'https://example.test/spring-sale' }]);
  });

  it('does not report twice for the same URL (module-level dedupe survives a remount)', async () => {
    const first = renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.seenCalls).toHaveLength(1);
    first.unmount();
    renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.seenCalls).toHaveLength(1);
  });

  it('switching to a different URL before the dwell time starts a fresh timer and never reports the old one', async () => {
    const { rerender } = renderHook(({ url }) => usePreviewSeenBeacon(url), {
      initialProps: { url: 'https://example.test/page-a' },
    });
    await act(async () => { await vi.advanceTimersByTimeAsync(5000); });
    rerender({ url: 'https://example.test/page-b' });
    await act(async () => { await vi.advanceTimersByTimeAsync(5000); }); // 10s since page-a's timer started, but it was cleared
    expect(state.seenCalls).toEqual([]);
    await act(async () => { await vi.advanceTimersByTimeAsync(3000); }); // 8s since page-b mounted
    expect(state.seenCalls).toEqual([{ url: 'https://example.test/page-b' }]);
  });

  it('unmounting before the dwell time elapses never reports', async () => {
    const { unmount } = renderHook(() => usePreviewSeenBeacon('https://example.test/spring-sale'));
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });
    unmount();
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.seenCalls).toEqual([]);
  });

  it('a null/undefined url never reports', async () => {
    renderHook(() => usePreviewSeenBeacon(null));
    await act(async () => { await vi.advanceTimersByTimeAsync(8000); });
    expect(state.seenCalls).toEqual([]);
  });
});
