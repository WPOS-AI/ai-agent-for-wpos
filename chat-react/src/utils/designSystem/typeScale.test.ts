// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import { buildDesignSystem, type KitTypeStyle } from './designSystem';
import { familyWeights, lineHeightPx, resolvedPx, scaleMeta, scaleRatio, sizePx, weightName } from './typeScale';

const style = (over: Partial<KitTypeStyle>): KitTypeStyle => ({ role: 'h1', fontFamily: '', fontSize: '', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '', ...over });

describe('weightName', () => {
  it('names numeric and keyword weights', () => {
    expect(weightName('400')).toBe('Regular');
    expect(weightName('600')).toBe('SemiBold');
    expect(weightName('bold')).toBe('Bold');
    expect(weightName('650')).toBe('650');
  });
});

describe('sizes and line heights', () => {
  it('measures rem and px sizes, refuses context-dependent ones', () => {
    expect(sizePx('2.5rem')).toBe(40);
    expect(sizePx('17px')).toBe(17);
    expect(sizePx('clamp(1rem, 5vw, 3rem)')).toBeNull();
  });

  it('reads a line height as a multiplier, em or a length', () => {
    expect(lineHeightPx(style({ fontSize: '2rem', lineHeight: '1.25' }))).toBe(40);
    expect(lineHeightPx(style({ fontSize: '2rem', lineHeight: '1.5em' }))).toBe(48);
    expect(lineHeightPx(style({ fontSize: '2rem', lineHeight: '36px' }))).toBe(36);
    expect(lineHeightPx(style({ fontSize: '2rem', lineHeight: '' }))).toBeNull();
    expect(lineHeightPx(style({ fontSize: 'clamp(1rem,2vw,2rem)', lineHeight: '1.2' }))).toBeNull();
  });
});

describe('scaleMeta', () => {
  it('prints size / line height, as the design does', () => {
    expect(scaleMeta(style({ fontSize: '2.625rem', lineHeight: '1.143' }))).toBe('42 / 48');
  });

  it('marks capitals', () => {
    expect(scaleMeta(style({ fontSize: '14px', lineHeight: '20px', textTransform: 'uppercase' }))).toBe('14 / 20 · caps');
  });

  it('shows the weight when there is no line height', () => {
    expect(scaleMeta(style({ role: 'button', fontSize: '15px', fontWeight: '600' }))).toBe('15 · SemiBold');
  });

  it('falls back to the raw size when it cannot be measured', () => {
    expect(scaleMeta(style({ fontSize: 'clamp(1rem,2vw,2rem)' }))).toBe('clamp(1rem,2vw,2rem)');
  });
});

describe('scaleRatio', () => {
  it('is the steady ratio between neighbouring headings', () => {
    const scale = [
      style({ role: 'h1', fontSize: '50px' }), style({ role: 'h2', fontSize: '40px' }),
      style({ role: 'h3', fontSize: '32px' }), style({ role: 'h4', fontSize: '25.6px' }),
      style({ role: 'body', fontSize: '16px' }),
    ];
    expect(scaleRatio(scale)).toBe(1.25);
  });

  it('is null without two measurable headings', () => {
    expect(scaleRatio([style({ role: 'h1', fontSize: '40px' })])).toBeNull();
    expect(scaleRatio([style({ role: 'body', fontSize: '16px' })])).toBeNull();
  });
});

describe('familyWeights', () => {
  const kit = buildDesignSystem({
    md: null, resolveAsset: (p) => p,
    wp: {
      site: {}, colors: [], fontSizes: [], spacing: [], radius: [], layout: null, sources: {},
      fonts: [{ slug: 'h', name: 'Heading', family: '"Playfair Display", serif' }],
      typography: [
        style({ role: 'h1', fontFamily: '"Playfair Display", serif', fontWeight: '700', fontSize: '2rem' }),
        style({ role: 'h3', fontFamily: 'Playfair Display', fontWeight: '400', fontSize: '1rem' }),
        style({ role: 'body', fontFamily: 'Poppins', fontWeight: '500', fontSize: '1rem' }),
      ],
    },
  });

  it('lists the weights the styles use for that family, lightest first', () => {
    expect(familyWeights(kit, '"Playfair Display", serif')).toBe('Regular 400 · Bold 700');
    expect(familyWeights(kit, 'Poppins')).toBe('Medium 500');
  });

  it('is empty for a family no style uses', () => {
    expect(familyWeights(kit, 'Lato')).toBe('');
  });
});

describe('resolvedPx — responsive sizes match the live page', () => {
  it('reads a plain length without touching the DOM', () => {
    expect(resolvedPx('2.15rem')).toBeCloseTo(34.4, 5);
  });

  it('lets the browser resolve a clamp() at the current viewport', () => {
    vi.stubGlobal('CSS', { supports: () => true });
    const spy = vi.spyOn(window, 'getComputedStyle').mockReturnValue({ fontSize: '47.36px' } as CSSStyleDeclaration);
    try {
      expect(sizePx('calc(2.15rem + (1vw - 0.2rem) * 1.333)')).toBe(47);
      expect(lineHeightPx(style({ fontSize: 'calc(2.15rem + (1vw - 0.2rem) * 1.333)', lineHeight: '1.125' }))).toBe(53);
    } finally {
      spy.mockRestore();
      vi.unstubAllGlobals();
    }
  });

  it('leaves an unresolvable value null', () => {
    expect(resolvedPx('')).toBeNull();
  });
});
