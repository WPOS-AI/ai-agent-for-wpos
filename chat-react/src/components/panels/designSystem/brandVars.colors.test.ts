import { describe, expect, it } from 'vitest';
import { brandVars } from './shared';
import { contrastRatio } from '../../../utils/designSystem/color';
import type { DesignSystem } from '../../../utils/designSystem/designSystem';

/* The UI element specimens draw from these variables. With the design's palette
   (Forest, Clay, Cream, Sand, Ink, Linen) they land on the design's own tones. */
const color = (slug: string, hex: string, role: string) => ({ slug, name: slug, color: hex, role });
const kit = {
  colors: [
    color('forest', '#2f4a3c', 'primary'), color('clay', '#b5643f', 'accent'), color('cream', '#f4efe6', 'background'),
    color('sand', '#e4d8c3', 'surface'), color('ink', '#221e19', 'text'), { ...color('linen', '#fffcf7', 'card'), name: 'Linen · Card' },
  ],
  fonts: [], typography: [], radius: [],
} as unknown as DesignSystem;

const vars = brandVars(kit) as Record<string, string>;
/** Within one step per channel: the variables are derived, the design's tones are hand-picked. */
const near = (actual: string, expected: string) => {
  const ch = (hex: string, i: number) => parseInt(hex.slice(1 + i * 2, 3 + i * 2), 16);
  for (let i = 0; i < 3; i++) expect(Math.abs(ch(actual, i) - ch(expected, i))).toBeLessThanOrEqual(1);
};

describe('brand variables for the UI specimens', () => {
  it('draws the notice fills as a light tint over white, not over the warm background', () => {
    near(vars['--bk-primary-soft'], '#e4e7e6'); // the design: #e4eae2
    near(vars['--bk-accent-soft'], '#f0e0d9'); // the design: #f0e2da
  });

  it('warms a hovered outline toward the surface tone, and darkens the primary hover like the design', () => {
    near(vars['--bk-primary-hover-soft'], '#ece4d4'); // the design: #e9e2d4
    near(vars['--bk-primary-hover'], '#253a2f'); // the design: #24382e
    near(vars['--bk-accent-ink'], '#884b2f'); // the design: #8a4a2e
  });

  it('keeps three steps of quiet text: body darker than muted, muted darker than faint', () => {
    const lum = (hex: string) => parseInt(hex.slice(1, 3), 16) + parseInt(hex.slice(3, 5), 16) + parseInt(hex.slice(5, 7), 16);
    expect(lum(vars['--bk-body'])).toBeLessThan(lum(vars['--bk-muted']));
    expect(lum(vars['--bk-muted'])).toBeLessThan(lum(vars['--bk-faint']));
  });
});

/* A site whose palette is purple, yellow, white and black (a real case): the UI specimens must stay readable. */
describe('brand variables for a bright, high-contrast palette', () => {
  const bright = {
    colors: [
      { slug: 'primary', name: 'Primary', color: '#4b3bb5', role: 'primary' },
      { slug: 'accent', name: 'Accent', color: '#ffe53b', role: 'accent' },
      { slug: 'bg', name: 'Background', color: '#ffffff', role: 'background' },
      { slug: 'surface', name: 'Surface', color: '#1c1c1c', role: 'surface' },
      { slug: 'text', name: 'Text', color: '#111111', role: 'text' },
    ],
    fonts: [], typography: [], radius: [],
  } as unknown as DesignSystem;
  const v = brandVars(bright) as Record<string, string>;
  const lum = (hex: string) => parseInt(hex.slice(1, 3), 16) + parseInt(hex.slice(3, 5), 16) + parseInt(hex.slice(5, 7), 16);

  it('does not paint chips and disabled controls with a near-black surface on a white page', () => {
    expect(lum(v['--bk-soft'])).toBeGreaterThan(600); // a light tint, not #1c1c1c
  });

  it('darkens a yellow accent until it reads as text, but keeps the design\'s Clay as it is', () => {
    expect(lum(v['--bk-accent-text'])).toBeLessThan(lum('#ffe53b') - 200);
    expect((brandVars(kit) as Record<string, string>)['--bk-accent-text'].toLowerCase()).toBe('#b5643f');
  });

  it('uses the surface colour itself when it sits close to the background (the design\'s sand on cream)', () => {
    expect(vars['--bk-soft'].toLowerCase()).toBe('#e4d8c3');
  });
});

const palette = (primary: string, bg: string, text: string) => ({
  colors: [
    { slug: 'primary', name: 'Primary', color: primary, role: 'primary' },
    { slug: 'accent', name: 'Accent', color: '#ff5a1f', role: 'accent' },
    { slug: 'bg', name: 'Background', color: bg, role: 'background' },
    { slug: 'text', name: 'Text', color: text, role: 'text' },
  ],
  fonts: [], typography: [], radius: [],
} as unknown as DesignSystem);

describe('the primary as text on its own soft fill', () => {
  it('a light, bright primary on a white page is darkened until the success notice text reads', () => {
    const p = brandVars(palette('#ffe53b', '#ffffff', '#111111')) as Record<string, string>;
    expect(contrastRatio(p['--bk-primary-text'], p['--bk-primary-soft'])!).toBeGreaterThanOrEqual(4.5);
    expect(p['--bk-primary-text'].toLowerCase()).not.toBe('#ffe53b');
  });

  it('a dark brand with a bright primary keeps a dark fill and bright text', () => {
    const p = brandVars(palette('#7be8ff', '#101418', '#f2f5f7')) as Record<string, string>;
    const lum = (hex: string) => parseInt(hex.slice(1, 3), 16) + parseInt(hex.slice(3, 5), 16) + parseInt(hex.slice(5, 7), 16);
    expect(lum(p['--bk-primary-soft'])).toBeLessThan(200); // a dark fill, not a pale tint
    expect(contrastRatio(p['--bk-primary-text'], p['--bk-primary-soft'])!).toBeGreaterThanOrEqual(4.5);
    expect(p['--bk-primary-text'].toLowerCase()).toBe('#7be8ff'); // the primary itself, still bright
  });

  it('a dark primary on a light page is left as it is', () => {
    expect((brandVars(kit) as Record<string, string>)['--bk-primary-text'].toLowerCase()).toBe('#2f4a3c');
  });
});
