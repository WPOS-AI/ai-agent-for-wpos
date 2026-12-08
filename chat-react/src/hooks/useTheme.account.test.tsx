/**
 * Command Center follows the account's saved Appearance choice (Workspace -> Settings).
 *
 * It used to follow only the browser's colour scheme. The account's choice is used while THIS browser has made none of its
 * own, a choice made in Command Center still wins, and the last known account choice is remembered so the page paints in it
 * straight away.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, renderHook, waitFor } from '@testing-library/react';

const getAccountTheme = vi.fn();
const setAccountTheme = vi.fn();
vi.mock('../services/api', () => ({ accountThemeApi: { get: () => getAccountTheme(), set: (t: string) => setAccountTheme(t) } }));

import { ACCOUNT_THEME_MIN_GAP_MS, ACCOUNT_THEME_REFRESH_MS, useTheme } from './useTheme';

const mockOsDark = (dark: boolean) => {
  window.matchMedia = ((q: string) => ({
    matches: q.includes('dark') ? dark : !dark,
    media: q, addEventListener: () => {}, removeEventListener: () => {}, addListener: () => {}, removeListener: () => {}, onchange: null, dispatchEvent: () => false,
  })) as unknown as typeof window.matchMedia;
};
const painted = () => document.documentElement.getAttribute('data-theme');

beforeEach(() => {
  localStorage.clear();
  document.documentElement.removeAttribute('data-theme');
  getAccountTheme.mockReset();
  setAccountTheme.mockReset().mockResolvedValue(undefined);
  mockOsDark(true); // the reported case: the OS is dark
});
afterEach(() => cleanup());

describe('useTheme with an account preference', () => {
  it('paints the account\'s Light even though the OS is dark, when this browser has chosen nothing', async () => {
    getAccountTheme.mockResolvedValue('light');
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('light'));
  });

  it('paints the account\'s Dark on a light OS', async () => {
    mockOsDark(false);
    getAccountTheme.mockResolvedValue('dark');
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));
  });

  it('"system" on the account follows the OS', async () => {
    mockOsDark(false);
    getAccountTheme.mockResolvedValue('system');
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('light'));
  });

  it('the account outranks an older choice this browser made on its own (Workspace says Light, this browser had Dark)', async () => {
    localStorage.setItem('wpchat_theme', 'dark');
    getAccountTheme.mockResolvedValue('light');
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('light'));
  });

  it('this browser\'s own choice is only the fallback while the account has none', async () => {
    localStorage.setItem('wpchat_theme', 'light');
    getAccountTheme.mockResolvedValue(null);
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('light'));
  });

  it('a theme picked in Command Center is applied at once and saved on the account', async () => {
    getAccountTheme.mockResolvedValue('dark');
    const { result } = renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));
    act(() => result.current.setPreference('light'));
    expect(painted()).toBe('light');
    expect(setAccountTheme).toHaveBeenCalledWith('light');
    expect(localStorage.getItem('wpchat_account_theme')).toBe('light');
  });

  it('a failed save leaves the pick applied here', async () => {
    getAccountTheme.mockResolvedValue('dark');
    setAccountTheme.mockRejectedValue(new Error('offline'));
    const { result } = renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));
    act(() => result.current.setPreference('light'));
    await act(async () => { await Promise.resolve(); });
    expect(painted()).toBe('light');
  });

  it('remembers the account choice and paints it before the request returns on the next load', async () => {
    getAccountTheme.mockResolvedValue('light');
    const first = renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('light'));
    expect(localStorage.getItem('wpchat_account_theme')).toBe('light');
    first.unmount();

    document.documentElement.removeAttribute('data-theme');
    getAccountTheme.mockReturnValue(new Promise(() => {})); // the next request is still in flight
    renderHook(() => useTheme());
    expect(painted()).toBe('light');
  });

  it('falls back to dark when the account never chose, and forgets a remembered choice the account has since cleared', async () => {
    localStorage.setItem('wpchat_account_theme', 'light');
    getAccountTheme.mockResolvedValue(null);
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));
    expect(localStorage.getItem('wpchat_account_theme')).toBeNull();
  });

  it('keeps the remembered choice when the request fails (offline, an older backend)', async () => {
    localStorage.setItem('wpchat_account_theme', 'light');
    getAccountTheme.mockRejectedValue(new Error('offline'));
    renderHook(() => useTheme());
    await act(async () => { await Promise.resolve(); });
    expect(painted()).toBe('light');
  });
});

describe('live sync with Workspace', () => {
  let now = 1_000_000;
  beforeEach(() => { now = 1_000_000; vi.spyOn(Date, 'now').mockImplementation(() => now); });
  afterEach(() => { vi.restoreAllMocks(); });
  const later = (ms: number) => { now += ms; };

  it('picks up a theme changed in Workspace when the tab regains focus, with no reload', async () => {
    getAccountTheme.mockResolvedValue('dark');
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));

    getAccountTheme.mockResolvedValue('light'); // the owner switched to Light in Workspace
    later(ACCOUNT_THEME_MIN_GAP_MS + 1);
    act(() => { window.dispatchEvent(new Event('focus')); });
    await waitFor(() => expect(painted()).toBe('light'));
  });

  it('picks it up when the tab becomes visible again', async () => {
    getAccountTheme.mockResolvedValue('dark');
    renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));

    getAccountTheme.mockResolvedValue('light');
    later(ACCOUNT_THEME_MIN_GAP_MS + 1);
    act(() => { document.dispatchEvent(new Event('visibilitychange')); });
    await waitFor(() => expect(painted()).toBe('light'));
  });

  it('re-reads on a timer while the tab is visible, and stops when it unmounts', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    try {
      getAccountTheme.mockResolvedValue('dark');
      const { unmount } = renderHook(() => useTheme());
      await act(async () => { await Promise.resolve(); });
      expect(getAccountTheme).toHaveBeenCalledTimes(1);

      later(ACCOUNT_THEME_REFRESH_MS);
      await act(async () => { vi.advanceTimersByTime(ACCOUNT_THEME_REFRESH_MS); });
      expect(getAccountTheme).toHaveBeenCalledTimes(2);

      unmount();
      later(ACCOUNT_THEME_REFRESH_MS);
      await act(async () => { vi.advanceTimersByTime(ACCOUNT_THEME_REFRESH_MS * 2); });
      expect(getAccountTheme).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('does not hammer the backend: a burst of focus events inside the minimum gap is one request', async () => {
    getAccountTheme.mockResolvedValue('dark');
    renderHook(() => useTheme());
    await act(async () => { await Promise.resolve(); });
    for (let i = 0; i < 5; i += 1) act(() => { window.dispatchEvent(new Event('focus')); });
    expect(getAccountTheme).toHaveBeenCalledTimes(1);
  });

  it('a stale answer never flips back a theme just picked here', async () => {
    getAccountTheme.mockResolvedValue('dark');
    const { result } = renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));

    // A refresh starts (the server still says dark), then the user picks Light before it answers.
    let answer: (v: string) => void = () => {};
    getAccountTheme.mockReturnValueOnce(new Promise<string>((r) => { answer = r; }));
    later(ACCOUNT_THEME_MIN_GAP_MS + 1);
    act(() => { window.dispatchEvent(new Event('focus')); });
    act(() => result.current.setPreference('light'));
    await act(async () => { answer('dark'); await Promise.resolve(); });
    expect(painted()).toBe('light');
  });

  it('does not refresh while the tab is hidden', async () => {
    getAccountTheme.mockResolvedValue('dark');
    renderHook(() => useTheme());
    await act(async () => { await Promise.resolve(); });
    getAccountTheme.mockClear();

    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
    later(ACCOUNT_THEME_MIN_GAP_MS + 1);
    act(() => { window.dispatchEvent(new Event('focus')); });
    expect(getAccountTheme).not.toHaveBeenCalled();
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
  });
});

describe('a pick that could not be saved (review of #614)', () => {
  let now = 1_000_000;
  beforeEach(() => { now = 1_000_000; vi.spyOn(Date, 'now').mockImplementation(() => now); });
  afterEach(() => { vi.restoreAllMocks(); });

  it('stays applied at the next poll instead of reverting to the account\'s older value, and is retried until it saves', async () => {
    getAccountTheme.mockResolvedValue('dark');
    setAccountTheme.mockRejectedValue(new Error('route not deployed'));
    const { result } = renderHook(() => useTheme());
    await waitFor(() => expect(painted()).toBe('dark'));

    act(() => result.current.setPreference('light'));
    await act(async () => { await Promise.resolve(); });
    expect(painted()).toBe('light');

    // The next poll: the account still says dark, but the pick was never saved, so it is retried and keeps winning.
    now += ACCOUNT_THEME_MIN_GAP_MS + 1;
    setAccountTheme.mockClear();
    act(() => { window.dispatchEvent(new Event('focus')); });
    await act(async () => { await Promise.resolve(); });
    expect(setAccountTheme).toHaveBeenCalledWith('light');
    expect(painted()).toBe('light');

    // Once the backend accepts it, polling goes back to following the account.
    setAccountTheme.mockResolvedValue(undefined);
    now += ACCOUNT_THEME_MIN_GAP_MS + 1;
    act(() => { window.dispatchEvent(new Event('focus')); });
    await act(async () => { await Promise.resolve(); await Promise.resolve(); });
    getAccountTheme.mockResolvedValue('dark'); // someone sets Dark in Workspace afterwards
    now += ACCOUNT_THEME_MIN_GAP_MS + 1;
    act(() => { window.dispatchEvent(new Event('focus')); });
    await waitFor(() => expect(painted()).toBe('dark'));
  });
});
