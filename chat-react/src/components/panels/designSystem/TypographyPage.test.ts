import { describe, expect, it } from 'vitest';
import { buildDesignSystem } from '../../../utils/designSystem/designSystem';
import { lightBrandColor } from './TypographyPage';

/** "## Colors\n- Name (role): #hex" lines, as live WordPress palette entries (the role is the slug). */
const kitFor = (lines: string) => buildDesignSystem({
  wp: {
    site: { name: 'A' }, fonts: [], fontSizes: [], typography: [], spacing: [], radius: [], layout: null, sources: {},
    colors: lines.split('\n').filter((l) => l.startsWith('- ')).map((l) => {
      const m = /^- (\w+) \((\w+)\): (#\w+)/.exec(l)!;
      return { slug: m[2], name: m[1], color: m[3] };
    }),
  },
  md: null,
  resolveAsset: () => null,
});

describe('lightBrandColor', () => {
  it('is the background on a light brand (cream on the dark panel)', () => {
    expect(lightBrandColor(kitFor('## Colors\n- Cream (background): #F4EFE6\n- Ink (text): #221E19'))).toBe('#F4EFE6');
  });

  it('is the text colour on a dark brand, never its near-black background', () => {
    expect(lightBrandColor(kitFor('## Colors\n- Black (background): #0A0A09\n- Cream (text): #F5F0E6'))).toBe('#F5F0E6');
  });

  it('is null when the brand names neither, so the panel greys are used', () => {
    expect(lightBrandColor(kitFor('## Colors\n- Forest (primary): #2F4C3C'))).toBeNull();
  });
});
