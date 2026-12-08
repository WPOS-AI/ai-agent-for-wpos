import { afterEach, describe, expect, it } from 'vitest';
import { LEGACY_STORAGE_KEYS, migrateLegacyStorageKeys } from './legacyStorage';

afterEach(() => {
  localStorage.clear();
  sessionStorage.clear();
});

describe('migrateLegacyStorageKeys', () => {
  it('moves every listed wpcursor key to its wpos name, in both storages', () => {
    for (const [oldKey] of LEGACY_STORAGE_KEYS) {
      localStorage.setItem(oldKey, `L:${oldKey}`);
      sessionStorage.setItem(oldKey, `S:${oldKey}`);
    }
    migrateLegacyStorageKeys();
    for (const [oldKey, newKey] of LEGACY_STORAGE_KEYS) {
      expect(localStorage.getItem(oldKey)).toBeNull();
      expect(sessionStorage.getItem(oldKey)).toBeNull();
      expect(localStorage.getItem(newKey)).toBe(`L:${oldKey}`);
      expect(sessionStorage.getItem(newKey)).toBe(`S:${oldKey}`);
    }
  });

  it('keeps an already-set new value and still removes the old key', () => {
    localStorage.setItem('wpcursor:chatWidthPct', '40');
    localStorage.setItem('wpos:chatWidthPct', '55');
    migrateLegacyStorageKeys();
    expect(localStorage.getItem('wpos:chatWidthPct')).toBe('55');
    expect(localStorage.getItem('wpcursor:chatWidthPct')).toBeNull();
  });

  it('moves per-site prefixed keys, keeping the suffix', () => {
    localStorage.setItem('wpcursor-design-system-history:site-42', '[1,2]');
    localStorage.setItem('wpcursor-design-system-history:site-7', '[3]');
    migrateLegacyStorageKeys();
    expect(localStorage.getItem('wpos-design-system-history:site-42')).toBe('[1,2]');
    expect(localStorage.getItem('wpos-design-system-history:site-7')).toBe('[3]');
    expect(localStorage.getItem('wpcursor-design-system-history:site-42')).toBeNull();
    expect(localStorage.getItem('wpcursor-design-system-history:site-7')).toBeNull();
  });

  it('leaves unrelated keys alone, keeps empty-string values, and is safe to run twice', () => {
    localStorage.setItem('wpchat_model', 'opus');
    localStorage.setItem('wpcursor_notify_dismissed', '');
    migrateLegacyStorageKeys();
    migrateLegacyStorageKeys();
    expect(localStorage.getItem('wpchat_model')).toBe('opus');
    expect(localStorage.getItem('wpos_notify_dismissed')).toBe('');
    expect(localStorage.getItem('wpcursor_notify_dismissed')).toBeNull();
  });

  it('every new key name is a wpos name (no old name maps to itself)', () => {
    for (const [oldKey, newKey] of LEGACY_STORAGE_KEYS) {
      expect(oldKey).toMatch(/^wpcursor/);
      expect(newKey).toMatch(/^wpos/);
    }
  });
});
