import { describe, expect, it } from 'vitest';
import { buildDesignSystem } from '../../../utils/designSystem/designSystem';
import { parseBrandKitMd } from '../../../utils/designSystem/brandKitMd';
import type { WpDesignSystem } from '../../../utils/designSystem/designSystem';
import { searchKit } from './search';

const labels = { overview: 'Overview', logo: 'Logo', colors: 'Colors', typography: 'Typography', ui: 'UI elements', spacing: 'Spacing & icons', moodboard: 'Moodboard' };

const live: WpDesignSystem = {
  site: { name: 'Acme' },
  colors: [{ slug: 'primary', name: 'Forest', color: '#2F4C3C' }, { slug: 'accent', name: 'Clay', color: '#B8643F' }],
  fonts: [{ slug: 'heading', name: 'Headings', family: 'Playfair Display' }],
  fontSizes: [], typography: [], spacing: [], radius: [], layout: null, sources: {},
};

const kit = buildDesignSystem({
  wp: live,
  resolveAsset: (p) => p,
  md: parseBrandKitMd([
    '## Logo', '- Primary: logo.svg',
    '## Icons', '- Home',
    '## Recent changes', '- Forest applied to 14 pages | 2h ago',
  ].join('\n')),
});

describe('searchKit', () => {
  it('finds nothing for an empty query', () => {
    expect(searchKit(kit, '   ', labels)).toEqual([]);
  });

  it('finds a colour by name or hex and points at the Colors page', () => {
    for (const q of ['forest', '#b8643f']) {
      const hit = searchKit(kit, q, labels).find((h) => h.page === 'colors');
      expect(hit, q).toBeTruthy();
    }
    expect(searchKit(kit, 'clay', labels)[0].swatch).toBe('#B8643F');
  });

  it('finds fonts, icons, logo versions and changes on their own pages', () => {
    expect(searchKit(kit, 'playfair', labels).some((h) => h.page === 'typography')).toBe(true);
    expect(searchKit(kit, 'home', labels).some((h) => h.page === 'spacing')).toBe(true);
    expect(searchKit(kit, 'primary', labels).some((h) => h.page === 'logo')).toBe(true);
    expect(searchKit(kit, '14 pages', labels).some((h) => h.page === 'overview')).toBe(true);
  });

  it('finds a page by its own name', () => {
    expect(searchKit(kit, 'moodb', labels)[0]).toMatchObject({ page: 'moodboard', label: 'Moodboard' });
  });

  it('is case-insensitive and capped', () => {
    expect(searchKit(kit, 'FOREST', labels).length).toBeGreaterThan(0);
    expect(searchKit(kit, 'o', labels).length).toBeLessThanOrEqual(8);
  });

  it('says nothing for a term nothing matches', () => {
    expect(searchKit(kit, 'zzzz', labels)).toEqual([]);
  });
});

describe('searchKit layout', () => {
  const layoutLabels = { grid: 'Layout grid', content: 'Content width', wide: 'Wide width', gap: 'Gap', columns: (n: number) => `${n} columns` };
  const withLayout = buildDesignSystem({
    wp: {
      site: { name: 'Acme' }, colors: [], fonts: [], fontSizes: [], typography: [], spacing: [], radius: [],
      layout: { contentSize: '645px', wideSize: '1340px', gap: '1.2rem' }, sources: {},
    } as never,
    resolveAsset: (p) => p,
    md: null,
  });

  it('finds a layout value and points at the Spacing & icons page', () => {
    for (const q of ['645', '1340px', '1.2rem', 'content width', 'wide', 'layout']) {
      const hit = searchKit(withLayout, q, labels, layoutLabels).find((h) => h.id.startsWith('layout:'));
      expect(hit, q).toBeTruthy();
      expect(hit?.page).toBe('spacing');
    }
  });

  it('names the value in the hit', () => {
    expect(searchKit(withLayout, '645', labels, layoutLabels)[0].label).toBe('Content width 645px');
  });

  it('adds no layout hits when the kit has no layout', () => {
    expect(searchKit(kit, 'content width', labels, layoutLabels)).toEqual([]);
  });
});
