import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { renderHook } from '@testing-library/react';
import { buildDesignSystem, type WpDesignSystem } from '../utils/designSystem/designSystem';
import { useDesignChangeLog } from './useDesignChangeLog';

const wp = (primary: string, modifiedAt?: number): WpDesignSystem => ({
  site: { name: 'Acme', host: 'acme.test' },
  colors: [{ slug: 'primary', name: 'Primary', color: primary }],
  fonts: [{ slug: 'heading', name: 'Heading', family: 'Playfair Display, serif' }],
  fontSizes: [], typography: [], spacing: [], radius: [], layout: null, sources: {},
  ...(modifiedAt ? { modifiedAt } : {}),
});
const kit = (primary: string, modifiedAt?: number) => buildDesignSystem({ wp: wp(primary, modifiedAt), md: null, resolveAsset: () => null });

beforeEach(() => { window.localStorage.clear(); vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] }); vi.setSystemTime(new Date('2026-10-23T10:00:00Z')); });
afterEach(() => vi.useRealTimers());

describe('useDesignChangeLog', () => {
  it('records nothing for the first read, then each real change the moment it is seen, with its own time', () => {
    const { result, rerender } = renderHook(({ k }) => useDesignChangeLog(k, true), { initialProps: { k: kit('#c9a227') } });
    expect(result.current.entries).toEqual([]);

    vi.setSystemTime(new Date('2026-10-23T10:05:00Z'));
    rerender({ k: kit('#d4af37') });
    expect(result.current.entries).toHaveLength(1);
    expect(result.current.entries[0]).toMatchObject({ kind: 'changed', group: 'color', label: 'Primary', from: '#C9A227', to: '#D4AF37', at: new Date('2026-10-23T10:05:00Z').getTime() });

    vi.setSystemTime(new Date('2026-10-23T10:09:00Z'));
    rerender({ k: kit('#111111') });
    expect(result.current.entries.map((e) => e.to)).toEqual(['#111111', '#D4AF37']);
    expect(result.current.entries[0].at).toBeGreaterThan(result.current.entries[1].at);
  });

  it('uses WordPress\'s last-modified time for a change made before the panel looked', () => {
    const { result, rerender } = renderHook(({ k }) => useDesignChangeLog(k, true), { initialProps: { k: kit('#c9a227') } });
    vi.setSystemTime(new Date('2026-10-23T12:00:00Z'));
    const modified = new Date('2026-10-23T11:20:00Z').getTime() / 1000;
    rerender({ k: kit('#d4af37', modified) });
    expect(result.current.entries[0].at).toBe(modified * 1000);
  });

  it('adds no entry when the same values are read again', () => {
    const { result, rerender } = renderHook(({ k }) => useDesignChangeLog(k, true), { initialProps: { k: kit('#c9a227') } });
    rerender({ k: kit('#c9a227') });
    rerender({ k: kit('#c9a227') });
    expect(result.current.entries).toEqual([]);
  });

  it('records nothing while the read is not live (loading, failed, or nothing reported)', () => {
    const { result, rerender } = renderHook(({ k, live }) => useDesignChangeLog(k, live), { initialProps: { k: kit('#c9a227'), live: true } });
    rerender({ k: kit('#d4af37'), live: false });
    expect(result.current.entries).toEqual([]);
    // the change is still new when the read does go live
    rerender({ k: kit('#d4af37'), live: true });
    expect(result.current.entries).toHaveLength(1);
  });

  it('keeps each site\'s history apart', () => {
    const other = (c: string) => buildDesignSystem({ wp: { ...wp(c), site: { name: 'Other', host: 'other.test' } }, md: null, resolveAsset: () => null });
    const a = renderHook(({ k }) => useDesignChangeLog(k, true), { initialProps: { k: kit('#c9a227') } });
    a.rerender({ k: kit('#d4af37') });
    const b = renderHook(() => useDesignChangeLog(other('#c9a227'), true));
    expect(a.result.current.entries).toHaveLength(1);
    expect(b.result.current.entries).toEqual([]);
  });
});
