/**
 * useSettings — single hook for the React Settings panel.
 *
 * Loads /settings on mount, revalidates on window focus, and exposes
 * helpers for the mutations from docs/settings-rest-contract.md.
 *
 * Optimistic semantics:
 *   - update(): apply patch to local state immediately, send PATCH,
 *     reconcile with server response. On error, roll back.
 *   - setSecret/clearSecret/validate: trigger a refetch on success
 *     so masked previews update.
 *
 * Cross-tab consistency: emits a `wpos:settings-updated` window
 * event on every successful mutation. Per §3 of resolved decisions
 * we don't broadcast across servers — but listening to this event
 * lets multiple <SettingsPanel/> instances on the same page stay
 * in sync without re-fetching independently.
 */

import * as React from 'react';
import {
  settingsApi,
  refreshSettingsSnapshot,
  getCachedSettingsSnapshot,
  invalidateSettingsSnapshot,
} from '../services/settingsApi';
import type {
  DeletableSecretKey,
  DeleteSecretResult,
  SecretKey,
  SetSecretResult,
  SettingsPatch,
  SettingsSnapshot,
  ValidatableKey,
  ValidateResult,
  ValidateWooValue,
} from '../types/settings';

const REFRESH_EVENT = 'wpos:settings-updated';

interface UseSettingsReturn {
  data: SettingsSnapshot | null;
  loading: boolean;
  error: Error | null;
  refresh: () => Promise<void>;
  update: (patch: SettingsPatch) => Promise<SettingsSnapshot>;
  /* `confirmReplace` is the answer to Migration\Guard refusing an occupied
     destination — see SettingsApi::setLicenseSecret, which forwards it to
     Bridge::queue. Declared here because the implementation already takes it
     and this interface did not, so no consumer of the hook could pass it
     without a type error: the transport existed and was unreachable.
     Nothing in the panel sets it to true yet — the licence field there has no
     confirmation control, so it stays false and the guard is exactly as strict
     as before. The confirmation UI is the onboarding screen's. */
  setSecret: (
    key: SecretKey,
    value: string,
    validate?: boolean,
    confirmReplace?: boolean,
  ) => Promise<SetSecretResult>;
  clearSecret: (key: DeletableSecretKey) => Promise<DeleteSecretResult>;
  validate: (key: ValidatableKey, value?: string | ValidateWooValue) => Promise<ValidateResult>;
}

export function useSettings(): UseSettingsReturn {
  // Seed from the shared session snapshot (warmed by App's preload) so the
  // panel paints instantly and multiple useSettings() instances don't each
  // refetch on mount.
  const [data, setData] = React.useState<SettingsSnapshot | null>(() => getCachedSettingsSnapshot());
  const [loading, setLoading] = React.useState<boolean>(() => getCachedSettingsSnapshot() === null);
  const [error, setError] = React.useState<Error | null>(null);

  // Mounted ref for safe state updates after unmount.
  const mountedRef = React.useRef(true);
  React.useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  // `force` bypasses the cache (post-mutation / focus revalidation). Otherwise
  // a warm cache returns with NO network call, and concurrent instances share a
  // single in-flight request via refreshSettingsSnapshot() — so opening Settings
  // hits /settings at most once, not once per useSettings() instance.
  const load = React.useCallback(async (force: boolean) => {
    const cached = getCachedSettingsSnapshot();
    if (!force && cached) {
      if (mountedRef.current) {
        setData(cached);
        setLoading(false);
      }
      return;
    }
    if (force) invalidateSettingsSnapshot();
    if (mountedRef.current && !cached) setLoading(true);
    setError(null);
    try {
      const snapshot = await refreshSettingsSnapshot();
      if (mountedRef.current) {
        setData(snapshot);
      }
    } catch (err) {
      if (mountedRef.current) {
        setError(err instanceof Error ? err : new Error(String(err)));
      }
    } finally {
      if (mountedRef.current) {
        setLoading(false);
      }
    }
  }, []);

  const refresh = React.useCallback(async () => {
    await load(true);
  }, [load]);

  // Initial (deduped) load + cross-instance refresh listener.
  React.useEffect(() => {
    void load(false);
    // H10: a single mutation fires REFRESH_EVENT across every useSettings()
    // instance AND a window 'focus' can fire alongside it — undebounced, each
    // listener kicked off its own forced refetch, fanning one mutation into N
    // network calls. Debounce the revalidation so a burst of focus/broadcast
    // events collapses into one forced load.
    let debounceId: ReturnType<typeof setTimeout> | null = null;
    const handler = () => {
      if (debounceId) clearTimeout(debounceId);
      debounceId = setTimeout(() => {
        debounceId = null;
        void load(true);
      }, 250);
    };
    window.addEventListener(REFRESH_EVENT, handler);
    window.addEventListener('focus', handler);
    return () => {
      if (debounceId) clearTimeout(debounceId);
      window.removeEventListener(REFRESH_EVENT, handler);
      window.removeEventListener('focus', handler);
    };
  }, [load]);

  const broadcast = React.useCallback(() => {
    window.dispatchEvent(new Event(REFRESH_EVENT));
  }, []);

  const update = React.useCallback(
    async (patch: SettingsPatch) => {
      // H2: capture the PRE-patch value of only the keys this call touches, so
      // rollback reverts just those keys via a functional setData. The old code
      // snapshotted the whole `data` object and, on rejection, restored that
      // stale snapshot wholesale — clobbering any interleaved successful
      // mutation that landed in between. Reverting only our own changed keys
      // (functionally, off `prev`) preserves concurrent successes.
      const patchKeys = Object.keys(patch) as Array<keyof SettingsSnapshot>;
      const revertEntries: Partial<SettingsSnapshot> = {};
      setData((prev) => {
        if (!prev) return prev;
        for (const k of patchKeys) {
          // Object.assign avoids the `Partial<T>[keyof T]` indexed-assignment
          // narrowing (which TS collapses to `never`); same runtime effect.
          Object.assign(revertEntries, { [k]: prev[k] });
        }
        return { ...prev, ...patch } as SettingsSnapshot;
      });
      try {
        const next = await settingsApi.update(patch);
        if (mountedRef.current) {
          setData(next);
        }
        broadcast();
        return next;
      } catch (err) {
        if (mountedRef.current) {
          // Revert only the keys we optimistically set, off the LATEST state,
          // leaving any interleaved successful changes to other keys intact.
          setData((prev) => (prev ? ({ ...prev, ...revertEntries } as SettingsSnapshot) : prev));
        }
        throw err;
      }
    },
    [broadcast],
  );

  const setSecret = React.useCallback(
    async (key: SecretKey, value: string, validate = false, confirmReplace = false) => {
      const result = await settingsApi.setSecret(key, value, validate, confirmReplace);
      // Refresh so masked preview + license/figma/woo `configured` flags update.
      await refresh();
      broadcast();
      return result;
    },
    [refresh, broadcast],
  );

  const clearSecret = React.useCallback(
    async (key: DeletableSecretKey) => {
      const result = await settingsApi.clearSecret(key);
      await refresh();
      broadcast();
      return result;
    },
    [refresh, broadcast],
  );

  const validate = React.useCallback(
    async (key: ValidatableKey, value?: string | ValidateWooValue) => {
      // Pure check, no state change.
      return settingsApi.validate(key, value);
    },
    [],
  );

  return { data, loading, error, refresh, update, setSecret, clearSecret, validate };
}

export default useSettings;
