import { describe, expect, it } from 'vitest';
import { buildDesignSystem, type WpDesignSystem } from './designSystem';
import { brandFontFaces, kitFamilies } from './brandTheme';
import type { SiteFont } from '../../hooks/useSiteFonts';

const wp = (over: Partial<WpDesignSystem> = {}): WpDesignSystem => ({
  site: { name: 'Acme' }, colors: [], fonts: [], fontSizes: [], typography: [], spacing: [], radius: [], layout: null, sources: {}, ...over,
});
const kit = (over: Partial<WpDesignSystem> = {}) => buildDesignSystem({ wp: wp(over), md: null, resolveAsset: (p) => p });
const font = (over: Partial<SiteFont>): SiteFont => ({
  id: 1, familyId: 1, family: 'Poppins', slug: 'poppins', weight: '400', style: 'normal', url: 'https://acme.test/wp-content/fonts/poppins-400.woff2', filename: 'a', size: 1, sourceZip: '', ...over,
});

describe('kitFamilies', () => {
  it('lists each family the kit names once, by its first font', () => {
    const k = kit({
      fonts: [{ slug: 'h', name: 'Heading', family: '"Playfair Display", serif' }, { slug: 'b', name: 'Body', family: 'Poppins, sans-serif' }],
      typography: [{ role: 'h1', fontFamily: 'playfair display', fontSize: '2rem', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '' }],
    });
    expect(kitFamilies(k)).toEqual(['Playfair Display', 'Poppins']);
  });

  it('is empty for a kit with no fonts', () => {
    expect(kitFamilies(kit())).toEqual([]);
  });
});

describe('brandFontFaces', () => {
  const k = kit({ fonts: [{ slug: 'b', name: 'Body', family: 'Poppins, sans-serif' }] });

  it("loads the kit's families from the Fonts Library, every weight and style", () => {
    const css = brandFontFaces(k, [
      font({}),
      font({ id: 2, weight: '600', style: 'italic', url: 'https://acme.test/p-600i.woff2' }),
      font({ id: 3, family: 'Lato', url: 'https://acme.test/lato.woff2' }),
    ]);
    expect(css).toContain('font-family:"Poppins"');
    expect(css).toContain('font-weight:600;font-style:italic');
    expect(css).not.toContain('Lato');
    expect(css.split('@font-face').length - 1).toBe(2);
  });

  it('matches the family case-insensitively', () => {
    expect(brandFontFaces(k, [font({ family: 'poppins' })])).toContain('@font-face');
  });

  it("is empty when the library holds none of the kit's fonts", () => {
    expect(brandFontFaces(k, [font({ family: 'Lato' })])).toBe('');
    expect(brandFontFaces(k, [])).toBe('');
  });

  it('never puts an unsafe url, name, weight or style into the stylesheet', () => {
    const css = brandFontFaces(k, [
      font({ id: 1, url: 'javascript:alert(1)' }),
      font({ id: 2, url: 'https://x.test/a.woff2");}body{display:none' }),
      font({ id: 3, family: 'Poppins"}body{x:y', url: 'https://x.test/b.woff2' }),
      font({ id: 4, weight: 'expression(1)', style: 'evil', url: 'https://x.test/c.woff2' }),
    ]);
    expect(css).not.toMatch(/javascript|display:none|body\{/);
    expect(css).toContain('font-weight:400;font-style:normal');
  });
});
