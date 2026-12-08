import { useState, useCallback, useEffect, useRef } from 'react';
import { accountThemeApi } from '../services/api';

type Theme = 'dark' | 'light';
type ThemePreference = 'system' | 'dark' | 'light';

const STORAGE_KEY = 'wpchat_theme';
/* The account's saved choice, remembered between loads so the page paints in it at once instead of in the default
   until the request returns. STORAGE_KEY is only this browser's FALLBACK: it is used while the account has no choice
   (never chose, or not reachable yet), and the account's choice outranks it. */
const ACCOUNT_STORAGE_KEY = 'wpchat_account_theme';
/* Live sync with Workspace: the account's choice is re-read when this tab comes back into view or gains focus, and every
   minute while it is visible, so a theme changed in Workspace shows up here without a reload. The gap stops a burst of focus
   events from becoming a burst of requests. */
export const ACCOUNT_THEME_REFRESH_MS = 60_000;
export const ACCOUNT_THEME_MIN_GAP_MS = 5_000;
/* Fired in-tab when the preference changes, so every useTheme() instance stays
   in sync (the applier in AppShell + the control in Settings are separate
   instances). Cross-tab sync rides the native 'storage' event. */
const CHANGE_EVENT = 'wpchat-theme-preference-change';

function isPreference(v: unknown): v is ThemePreference {
  return v === 'system' || v === 'dark' || v === 'light';
}

function readCachedAccountPreference(): ThemePreference | null {
  try {
    const saved = localStorage.getItem(ACCOUNT_STORAGE_KEY);
    return isPreference(saved) ? saved : null;
  } catch {
    return null;
  }
}

function readSystemTheme(): Theme {
  try {
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  } catch {
    return 'dark';
  }
}

export function useTheme() {
  /* This browser's own last choice. 'system' follows the OS; 'dark'/'light' pin it.
     Back-compat: the key historically held only 'dark'/'light', and those
     still load as a pinned preference. It is the FALLBACK: the account's choice (below) outranks it. */
  const [localPref, setPreferenceState] = useState<ThemePreference | null>(() => {
    try {
      const saved = localStorage.getItem(STORAGE_KEY);
      if (isPreference(saved)) return saved;
    } catch { /* localStorage unavailable */ }
    return null;
  });

  /* The account's saved choice: ONE value shared by Workspace and Command Center. Workspace's Settings writes it, and
     so does a theme picked here (setPreference), so both surfaces always agree. While it is known it decides the theme,
     even over an older choice this browser made on its own, which is what made Command Center look like it ignored
     Workspace. This browser's own choice only applies while the account has none. */
  const [accountPref, setAccountPref] = useState<ThemePreference | null>(readCachedAccountPreference);
  /* A pick made HERE is newer than anything the server can tell us until it has been saved. `pickGeneration` counts picks,
     `savesInFlight` the saves still on the wire: an answer that was requested before a pick, or arrives while one is being
     saved, is stale and must not flip the theme back. */
  const pickGeneration = useRef(0);
  const savesInFlight = useRef(0);
  const lastFetchAt = useRef(0);
  /* A pick whose save failed (offline, or the backend route is not deployed yet). It stays applied here instead of being
     replaced by the account's older value at the next poll, and the save is retried on each poll until it lands. */
  const unsavedPick = useRef<ThemePreference | null>(null);
  useEffect(() => {
    let cancelled = false;
    const refresh = () => {
      if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
      const now = Date.now();
      if (now - lastFetchAt.current < ACCOUNT_THEME_MIN_GAP_MS) return;
      lastFetchAt.current = now;
      const generation = pickGeneration.current;
      if (unsavedPick.current) {
        // Not saved yet: try again, and do not let the account's old value override the pick in the meantime.
        const pending = unsavedPick.current;
        savesInFlight.current += 1;
        accountThemeApi.set(pending)
          .then(() => { if (unsavedPick.current === pending) unsavedPick.current = null; })
          .catch(() => { /* still not saved: keep the pick, try again at the next poll */ })
          .finally(() => { savesInFlight.current -= 1; pickGeneration.current += 1; });
        return;
      }
      accountThemeApi.get()
        .then((t) => {
          if (cancelled) return;
          if (generation !== pickGeneration.current || savesInFlight.current > 0) return; // stale: a newer pick was made here
          // The account answered: take what it says, including "never chose" (null), and remember it for the next load.
          const next = isPreference(t) ? t : null;
          setAccountPref(next);
          try {
            if (next) localStorage.setItem(ACCOUNT_STORAGE_KEY, next);
            else localStorage.removeItem(ACCOUNT_STORAGE_KEY);
          } catch { /* localStorage unavailable */ }
        })
        .catch(() => { /* offline or old backend: keep the remembered choice, else the default */ });
    };
    const onVisible = () => { if (document.visibilityState === 'visible') refresh(); };
    refresh();
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('focus', refresh);
    const timer = window.setInterval(refresh, ACCOUNT_THEME_REFRESH_MS);
    return () => {
      cancelled = true;
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('focus', refresh);
      window.clearInterval(timer);
    };
  }, []);

  const preference: ThemePreference = accountPref ?? localPref ?? 'dark';

  const [systemTheme, setSystemTheme] = useState<Theme>(readSystemTheme);

  /* Track the OS scheme so a 'system' preference follows it live. */
  useEffect(() => {
    let mq: MediaQueryList;
    try {
      mq = window.matchMedia('(prefers-color-scheme: dark)');
    } catch {
      return;
    }
    const onChange = (e: MediaQueryListEvent) => setSystemTheme(e.matches ? 'dark' : 'light');
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);

  /* Stay in sync with every other useTheme() instance (same tab via the custom
     event, other tabs via 'storage'). */
  useEffect(() => {
    const onCustom = (e: Event) => {
      const detail = (e as CustomEvent).detail;
      if (isPreference(detail)) { setPreferenceState(detail); setAccountPref(detail); }
    };
    const onStorage = (e: StorageEvent) => {
      if (e.key === STORAGE_KEY && isPreference(e.newValue)) { setPreferenceState(e.newValue); setAccountPref(e.newValue); }
    };
    window.addEventListener(CHANGE_EVENT, onCustom);
    window.addEventListener('storage', onStorage);
    return () => {
      window.removeEventListener(CHANGE_EVENT, onCustom);
      window.removeEventListener('storage', onStorage);
    };
  }, []);

  /* The EFFECTIVE theme that actually paints. */
  const theme: Theme = preference === 'system' ? systemTheme : preference;

  useEffect(() => {
    document.documentElement.setAttribute('data-theme', theme);
    // Re-theme any already-open Monaco editor (code viewers) live so it
    // follows light/dark instead of keeping the theme it was created with.
    try {
      const monaco = (window as unknown as { monaco?: { editor?: { setTheme(name: string): void } } }).monaco;
      monaco?.editor?.setTheme(theme === 'light' ? 'wpos-light' : 'wpos-dark');
    } catch { /* monaco not loaded yet, editors read the theme at creation */ }
  }, [theme]);

  const setPreference = useCallback((p: ThemePreference) => {
    setPreferenceState(p);
    // The pick becomes the account's choice too (it outranks the local fallback), here at once and on the server below.
    setAccountPref(p);
    try {
      localStorage.setItem(STORAGE_KEY, p);
      localStorage.setItem(ACCOUNT_STORAGE_KEY, p);
    } catch { /* localStorage unavailable */ }
    // Save it on the account so Workspace shows the same theme. A failure leaves the pick applied here.
    pickGeneration.current += 1;
    savesInFlight.current += 1;
    unsavedPick.current = p;
    accountThemeApi.set(p)
      .then(() => { if (unsavedPick.current === p) unsavedPick.current = null; })
      .catch(() => { /* offline or an older backend: unsavedPick keeps the pick until a later save lands */ })
      // Bump again when the save settles: a read that started after the pick but while the save was still in flight
      // could otherwise return the old value after the save and pass the staleness check.
      .finally(() => { savesInFlight.current -= 1; pickGeneration.current += 1; });
    try {
      window.dispatchEvent(new CustomEvent(CHANGE_EVENT, { detail: p }));
    } catch { /* CustomEvent unavailable */ }
  }, []);

  /* Back-compat for any caller still doing a binary set. */
  const setTheme = useCallback((t: Theme) => setPreference(t), [setPreference]);

  return { theme, preference, setPreference, setTheme };
}
