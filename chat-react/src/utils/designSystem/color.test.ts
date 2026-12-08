import { describe, expect, it, vi } from 'vitest';
import { contrastRatio, isNamedColor, mix, parseColor, readableOn, saturation, shade, tint, toHex, wcagLevel } from './color';

describe('parseColor', () => {
  it('reads hex in every length, rgb() and hsl()', () => {
    expect(parseColor('#2F4C3C')).toEqual({ r: 47, g: 76, b: 60 });
    expect(parseColor('#fff')).toEqual({ r: 255, g: 255, b: 255 });
    expect(parseColor('#00000080')).toMatchObject({ r: 0, g: 0, b: 0 }); // translucent: also carries `a`
    expect(parseColor('rgb(10, 20, 30)')).toEqual({ r: 10, g: 20, b: 30 });
    expect(parseColor('rgba(10 20 30 / 0.5)')).toMatchObject({ r: 10, g: 20, b: 30 });
    expect(parseColor('hsl(0, 100%, 50%)')).toEqual({ r: 255, g: 0, b: 0 });
  });

  it('answers null for what it cannot measure instead of guessing', () => {
    expect(parseColor('var(--brand)')).toBeNull();
    expect(parseColor('tomato')).toBeNull();
    expect(parseColor('#12345')).toBeNull();
    expect(parseColor('')).toBeNull();
  });
});

describe('contrastRatio', () => {
  it('matches the WCAG reference values', () => {
    expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5);
    expect(contrastRatio('#ffffff', '#ffffff')).toBeCloseTo(1, 5);
    // #767676 on white is the classic "just passes AA" grey.
    expect(contrastRatio('#767676', '#ffffff')).toBeGreaterThan(4.5);
    expect(contrastRatio('#777777', '#ffffff')).toBeLessThan(4.5);
  });

  it('is symmetric and null when a colour is unmeasurable', () => {
    expect(contrastRatio('#123456', '#fedcba')).toBeCloseTo(contrastRatio('#fedcba', '#123456') as number, 10);
    expect(contrastRatio('var(--x)', '#ffffff')).toBeNull();
  });
});

describe('wcagLevel', () => {
  it('sorts a ratio into its level at the 7, 4.5 and 3 thresholds', () => {
    expect(wcagLevel(7)).toBe('AAA');
    expect(wcagLevel(4.5)).toBe('AA');
    expect(wcagLevel(4.49)).toBe('AA large');
    expect(wcagLevel(3)).toBe('AA large');
    expect(wcagLevel(2.99)).toBe('fail');
  });
});

describe('tint, shade, readableOn', () => {
  it('mixes toward white and black', () => {
    expect(tint('#000000', 0.5)).toBe('#808080');
    expect(tint('#336699', 0)).toBe('#336699');
    expect(tint('#336699', 1)).toBe('#FFFFFF');
    expect(shade('#ffffff', 0.5)).toBe('#808080');
    expect(tint('var(--x)', 0.5)).toBeNull();
  });

  it('picks the more readable of two colours', () => {
    expect(readableOn('#000000', '#ffffff', '#111111')).toBe('#ffffff');
    expect(readableOn('#ffffff', '#fafafa', '#111111')).toBe('#111111');
    expect(readableOn('var(--x)', '#ffffff', '#111111')).toBe('#111111');
  });

  it('round-trips through toHex', () => {
    expect(toHex({ r: 47, g: 76, b: 60 })).toBe('#2F4C3C');
  });

  it('rates saturation from grey to vivid', () => {
    expect(saturation('#808080')).toBe(0);
    expect(saturation('#ff0000')).toBe(1);
  });
});

describe('mix', () => {
  it('blends one colour toward another', () => {
    expect(mix('#000000', '#ffffff', 0.5)).toBe('#808080');
    expect(mix('#2F4A3C', '#F4EFE6', 0)).toBe('#2F4A3C');
    expect(mix('#2F4A3C', '#F4EFE6', 1)).toBe('#F4EFE6');
  });

  it('is null when either colour cannot be measured', () => {
    expect(mix('var(--a)', '#ffffff', 0.5)).toBeNull();
    expect(mix('#ffffff', 'tomato', 0.5)).toBeNull();
  });
});

describe('translucent colours', () => {
  it('reads the alpha of 4 and 8 digit hex, rgba() and hsla()', () => {
    expect(parseColor('#1234')?.a).toBeCloseTo(0.267, 2);
    expect(parseColor('#11223380')?.a).toBeCloseTo(0.502, 2);
    expect(parseColor('rgba(0, 0, 0, 0.2)')?.a).toBe(0.2);
    expect(parseColor('rgb(0 0 0 / 50%)')?.a).toBe(0.5);
    expect(parseColor('hsla(10, 50%, 50%, 0.3)')?.a).toBe(0.3);
  });

  it('leaves alpha off an opaque colour', () => {
    expect(parseColor('#112233')).toEqual({ r: 17, g: 34, b: 51 });
    expect(parseColor('rgba(1, 2, 3, 1)')).toEqual({ r: 1, g: 2, b: 3 });
  });

  it('does not measure contrast for a translucent colour: it depends on what is behind it', () => {
    expect(contrastRatio('#000000', 'rgba(0,0,0,0.05)')).toBeNull();
    expect(contrastRatio('#00000080', '#ffffff')).toBeNull();
    expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 0);
  });
});

describe('isNamedColor', () => {
  it('needs a browser to know the names, and refuses css-wide keywords', () => {
    expect(isNamedColor('tomato')).toBe(false); // jsdom has no CSS.supports
    vi.stubGlobal('CSS', { supports: () => true });
    try {
      expect(isNamedColor('tomato')).toBe(true);
      expect(isNamedColor('inherit')).toBe(false);
      expect(isNamedColor('transparent')).toBe(false);
      expect(isNamedColor('#fff')).toBe(false);
    } finally {
      vi.unstubAllGlobals();
    }
  });
});
