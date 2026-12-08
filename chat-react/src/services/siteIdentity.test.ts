import { describe, expect, it } from 'vitest';
import {
  SITE_MISMATCH_GUARD_KEY,
  SITE_MISMATCH_BACKEND_MESSAGE,
  SITE_MISMATCH_GUARD_MS,
  clearMismatchGuard,
  isSiteIdentityMismatch,
  nextMismatchRecovery,
} from './siteIdentity';

const memoryStore = (initial: Record<string, string> = {}) => {
  const data = { ...initial };
  return {
    data,
    getItem: (k: string) => (k in data ? data[k] : null),
    setItem: (k: string, v: string) => { data[k] = v; },
    removeItem: (k: string) => { delete data[k]; },
  };
};

describe('isSiteIdentityMismatch', () => {
  it('recognises the backend message, in any case', () => {
    expect(isSiteIdentityMismatch({ error: 'Site ID does not match authenticated session' })).toBe(true);
    expect(isSiteIdentityMismatch({ error: 'site id does not match authenticated session.' })).toBe(true);
  });

  it('matches on the one named constant, so the matcher and the constant cannot drift apart', () => {
    expect(isSiteIdentityMismatch({ error: SITE_MISMATCH_BACKEND_MESSAGE })).toBe(true);
    expect(isSiteIdentityMismatch({ error: SITE_MISMATCH_BACKEND_MESSAGE.toUpperCase() })).toBe(true);
    expect(isSiteIdentityMismatch({ error: `Error: ${SITE_MISMATCH_BACKEND_MESSAGE}.` })).toBe(true);
    // Records the text the backend sends today. This is a client-side record, not a
    // backend test: it cannot notice the backend rewording the message.
    expect(SITE_MISMATCH_BACKEND_MESSAGE).toBe('Site ID does not match authenticated session');
  });

  it('also accepts a code or reason of site_mismatch, which the backend does NOT send yet (forward compatibility only)', () => {
    expect(isSiteIdentityMismatch({ code: 'site_mismatch' })).toBe(true);
    expect(isSiteIdentityMismatch({ reason: 'site_mismatch' })).toBe(true);
  });

  it('leaves every other MCP setup error alone', () => {
    expect(isSiteIdentityMismatch({ error: 'Site ID is required' })).toBe(false);
    expect(isSiteIdentityMismatch({ error: 'MCP setup failed', reason: 'stale_credentials' })).toBe(false);
    expect(isSiteIdentityMismatch({})).toBe(false);
    expect(isSiteIdentityMismatch(null)).toBe(false);
    expect(isSiteIdentityMismatch(undefined)).toBe(false);
  });
});

describe('nextMismatchRecovery', () => {
  it('reloads the first time and remembers it', () => {
    const store = memoryStore();
    expect(nextMismatchRecovery(store, 1_000)).toBe('reload');
    expect(store.data[SITE_MISMATCH_GUARD_KEY]).toBe('1000');
  });

  it('shows the reconnect screen when the mismatch is back right after our own reload (no loop)', () => {
    const store = memoryStore();
    nextMismatchRecovery(store, 1_000);
    expect(nextMismatchRecovery(store, 1_000 + 5_000)).toBe('reconnect');
    expect(nextMismatchRecovery(store, 1_000 + SITE_MISMATCH_GUARD_MS - 1)).toBe('reconnect');
  });

  it('a mismatch long after the last one is a separate event and gets its own reload', () => {
    const store = memoryStore();
    nextMismatchRecovery(store, 1_000);
    expect(nextMismatchRecovery(store, 1_000 + SITE_MISMATCH_GUARD_MS + 1)).toBe('reload');
  });

  it('never risks a reload loop when storage cannot remember the reload', () => {
    expect(nextMismatchRecovery(null)).toBe('reconnect');
    const broken = {
      getItem: () => { throw new Error('blocked'); },
      setItem: () => { throw new Error('blocked'); },
      removeItem: () => { throw new Error('blocked'); },
    };
    expect(nextMismatchRecovery(broken)).toBe('reconnect');
    expect(() => clearMismatchGuard(broken)).not.toThrow();
  });
});

describe('clearMismatchGuard', () => {
  it('forgets the reload, so the next separate mismatch reloads again', () => {
    const store = memoryStore();
    nextMismatchRecovery(store, 1_000);
    clearMismatchGuard(store);
    expect(store.data[SITE_MISMATCH_GUARD_KEY]).toBeUndefined();
    expect(nextMismatchRecovery(store, 1_001)).toBe('reload');
  });

  it('is fine without a store', () => {
    expect(() => clearMismatchGuard(null)).not.toThrow();
  });
});
