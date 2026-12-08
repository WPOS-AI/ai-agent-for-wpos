import { describe, expect, it } from 'vitest';
import { spacingBase } from './SpacingIconsPage';
import type { KitLength } from '../../../utils/designSystem/designSystem';

const step = (px: number | null, size = `${px}px`): KitLength => ({ slug: `s${px}`, name: '', size, px });

describe('spacingBase', () => {
  it('finds the 8 base of a 4/8/12/16/24/32/48/64 scale (4 is a half step)', () => {
    expect(spacingBase([4, 8, 12, 16, 24, 32, 48, 64].map((n) => step(n)))).toBe(8);
  });

  it('falls to 4 when fewer than three quarters of the steps are multiples of 8', () => {
    expect(spacingBase([4, 8, 12, 20, 28].map((n) => step(n)))).toBe(4);
  });

  it('shows no base for a scale it cannot measure or that has fewer than three steps', () => {
    expect(spacingBase([step(8), step(16)])).toBeNull();
    expect(spacingBase([step(null, 'clamp(1rem, 2vw, 3rem)'), step(null, 'var(--x)'), step(null, 'var(--y)')])).toBeNull();
    expect(spacingBase([7, 11, 13].map((n) => step(n)))).toBeNull();
  });
});
