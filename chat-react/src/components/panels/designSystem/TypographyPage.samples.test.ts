import { describe, expect, it } from 'vitest';
import { SAMPLE_SCALE, sampleLineHeight, sampleSize } from './TypographyPage';

/* The type scale samples are drawn at about two thirds of their real size, as in the design. */
describe('type scale samples', () => {
  it('draws a sample at the design scale, never above 44px', () => {
    expect(SAMPLE_SCALE).toBe(0.65);
    expect(sampleSize('42px')).toBe('min(calc(42px * 0.65), 44px)');
    expect(sampleSize('')).toBeUndefined();
  });

  it('scales a length line height with the size and keeps the line at 1.3x the drawn size or more', () => {
    expect(sampleLineHeight('42px', '48px')).toBe('max(calc(48px * 0.65), calc(42px * 0.65 * 1.3))');
  });

  it('passes a unitless line height through, and falls back to 1.3 when there is none', () => {
    expect(sampleLineHeight('16px', '1.5')).toBe(1.5);
    expect(sampleLineHeight('16px', '')).toBe(1.3);
  });
});
