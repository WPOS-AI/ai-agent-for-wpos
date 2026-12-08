import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { buildDesignSystem, type WpDesignSystem } from './designSystem';
import { agoKey, changeTime, diffSnapshots, readHistory, recordLiveRead, snapshotOf } from './changeLog';

const labels = { content: 'Content width', wide: 'Wide width', gap: 'Gap', space: (n: string) => `Spacing ${n}`, radius: (n: string) => `Radius ${n}` };

const wp = (over: Partial<WpDesignSystem> = {}): WpDesignSystem => ({
  site: { name: 'Acme', host: 'acme.test' },
  colors: [{ slug: 'primary', name: 'Primary', color: '#c9a227' }, { slug: 'text', name: 'Text', color: '#f5f0e6' }],
  fonts: [{ slug: 'heading', name: 'Heading', family: 'Playfair Display, serif' }],
  fontSizes: [], typography: [],
  spacing: [{ slug: 'sm', name: 'Sm', size: '0.5rem' }],
  radius: [], layout: { contentSize: '645px', wideSize: '1340px', gap: '1.2rem' },
  sources: {},
  ...over,
});
const snap = (over: Partial<WpDesignSystem> = {}) => snapshotOf(buildDesignSystem({ wp: wp(over), md: null, resolveAsset: () => null }), labels);

beforeEach(() => window.localStorage.clear());
afterEach(() => vi.unstubAllGlobals());

describe('snapshotOf', () => {
  it('tracks the live colours, fonts, spacing, radius and layout, and nothing from a guide', () => {
    const s = snap();
    expect(Object.values(s).map((v) => `${v.label}=${v.value}`)).toEqual([
      'Primary=#C9A227', 'Text=#F5F0E6', 'Heading=Playfair Display, serif', 'Spacing Sm=0.5rem',
      'Content width=645px', 'Wide width=1340px', 'Gap=1.2rem',
    ]);
  });
});

describe('diffSnapshots', () => {
  it('reports a changed, an added and a removed value', () => {
    const prev = snap();
    const next = snap({
      colors: [{ slug: 'primary', name: 'Primary', color: '#d4af37' }, { slug: 'accent', name: 'Accent', color: '#ff0000' }],
    });
    const d = diffSnapshots(prev, next, 1000);
    expect(d).toContainEqual({ kind: 'changed', group: 'color', label: 'Primary', from: '#C9A227', to: '#D4AF37', at: 1000 });
    expect(d).toContainEqual({ kind: 'added', group: 'color', label: 'Accent', to: '#FF0000', at: 1000 });
    expect(d).toContainEqual({ kind: 'removed', group: 'color', label: 'Text', from: '#F5F0E6', at: 1000 });
  });

  it('is empty when nothing differs', () => {
    expect(diffSnapshots(snap(), snap(), 1)).toEqual([]);
  });

  it('does not log hex case as a change', () => {
    expect(diffSnapshots(snap(), snap({ colors: [{ slug: 'primary', name: 'Primary', color: '#C9A227' }, { slug: 'text', name: 'Text', color: '#F5F0E6' }] }), 1)).toEqual([]);
  });
});

describe('recordLiveRead', () => {
  it('only sets a baseline the first time, so nothing is invented', () => {
    expect(recordLiveRead('acme.test', snap(), 1000)).toEqual([]);
    expect(readHistory('acme.test')).toEqual([]);
  });

  it('logs a later difference with its time, newest first, and keeps it across reads', () => {
    recordLiveRead('acme.test', snap(), 1000);
    const after = recordLiveRead('acme.test', snap({ colors: [{ slug: 'primary', name: 'Primary', color: '#d4af37' }, { slug: 'text', name: 'Text', color: '#f5f0e6' }] }), 2000);
    expect(after).toEqual([{ kind: 'changed', group: 'color', label: 'Primary', from: '#C9A227', to: '#D4AF37', at: 2000 }]);

    // the same live values read again add nothing
    expect(recordLiveRead('acme.test', snap({ colors: [{ slug: 'primary', name: 'Primary', color: '#d4af37' }, { slug: 'text', name: 'Text', color: '#f5f0e6' }] }), 3000)).toHaveLength(1);

    const later = recordLiveRead('acme.test', snap({ colors: [{ slug: 'primary', name: 'Primary', color: '#111111' }, { slug: 'text', name: 'Text', color: '#f5f0e6' }] }), 4000);
    expect(later.map((e) => e.at)).toEqual([4000, 2000]);
  });

  it('keeps each site\'s history apart', () => {
    recordLiveRead('a.test', snap(), 1);
    recordLiveRead('a.test', snap({ spacing: [] }), 2);
    expect(readHistory('a.test')).toHaveLength(1);
    expect(readHistory('b.test')).toEqual([]);
  });

  it('does not record an empty read (WordPress reported nothing)', () => {
    recordLiveRead('acme.test', snap(), 1);
    expect(recordLiveRead('acme.test', {}, 2)).toEqual([]);
    // the baseline survived: the next real read is compared with it
    expect(recordLiveRead('acme.test', snap({ spacing: [] }), 3)).toHaveLength(1);
  });

  it('survives storage that is blocked or holds junk', () => {
    window.localStorage.setItem('wpos-design-system-history:acme.test', '{not json');
    expect(recordLiveRead('acme.test', snap(), 1)).toEqual([]);
    vi.stubGlobal('localStorage', { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } });
    expect(() => recordLiveRead('acme.test', snap(), 2)).not.toThrow();
  });
});

describe('agoKey', () => {
  it('uses the compact form of the design', () => {
    const now = 10 * 86400_000;
    expect(agoKey(now - 30_000, now)).toEqual({ key: 'now', n: 0 });
    expect(agoKey(now - 5 * 60_000, now)).toEqual({ key: 'minutes', n: 5 });
    expect(agoKey(now - 2 * 3600_000, now)).toEqual({ key: 'hours', n: 2 });
    expect(agoKey(now - 3 * 86400_000, now)).toEqual({ key: 'days', n: 3 });
  });
});

describe('the time of a change', () => {
  it('is WordPress\'s own last-modified time when that falls after the previous read, so a change made while the panel was closed keeps its real time', () => {
    expect(changeTime(1000, 9000, 5000)).toBe(5000);
  });

  it('is the moment it was seen when WordPress gave no time, an older one, or one in the future', () => {
    expect(changeTime(1000, 9000, null)).toBe(9000);
    expect(changeTime(1000, 9000, 0)).toBe(9000);
    expect(changeTime(6000, 9000, 5000)).toBe(9000); // modified before the previous read: not this change
    expect(changeTime(1000, 9000, 20000)).toBe(9000); // never a time in the future
    expect(changeTime(undefined, 9000, 5000)).toBe(5000);
  });

  it('stamps a logged change with that time', () => {
    recordLiveRead('acme.test', snap(), 1000);
    const entries = recordLiveRead('acme.test', snap({ colors: [{ slug: 'primary', name: 'Primary', color: '#d4af37' }, { slug: 'text', name: 'Text', color: '#f5f0e6' }] }), 9000, 5000);
    expect(entries[0].at).toBe(5000);
  });

  it('keeps the newest first and the older entries across reads', () => {
    recordLiveRead('acme.test', snap(), 1000);
    recordLiveRead('acme.test', snap({ spacing: [] }), 2000);
    const entries = recordLiveRead('acme.test', snap({ spacing: [], fonts: [] }), 3000);
    expect(entries.map((e) => `${e.group}:${e.kind}:${e.at}`)).toEqual(['font:removed:3000', 'space:removed:2000']);
  });

  it('does not stamp anything when nothing changed, however often it is read', () => {
    recordLiveRead('acme.test', snap(), 1000);
    for (let t = 2000; t < 8000; t += 1000) recordLiveRead('acme.test', snap(), t, t - 500);
    expect(readHistory('acme.test')).toEqual([]);
  });

  it('groups what changed so each reads as colour, font or setting', () => {
    const d = diffSnapshots(snap(), snap({ fonts: [{ slug: 'heading', name: 'Heading', family: 'Lato, sans-serif' }], spacing: [{ slug: 'sm', name: 'Sm', size: '1rem' }] }), 1);
    expect(d.map((e) => e.group).sort()).toEqual(['font', 'space']);
  });
});
