import { describe, expect, it } from 'vitest';
import { buildDesignSystem } from '../../../utils/designSystem/designSystem';
import type { WpDesignSystem } from '../../../utils/designSystem/designSystem';
import { tint } from '../../../utils/designSystem/color';
import { TINT_STEPS, roleName, tintColors } from './ColorsPage';

const live = (colors: { slug: string; name: string; color: string }[]): WpDesignSystem => ({
  site: { name: 'Acme' }, colors, fonts: [], fontSizes: [], typography: [], spacing: [], radius: [], layout: null, sources: {},
});

const kit = buildDesignSystem({
  wp: live([
    { slug: 'primary', name: 'Forest', color: '#2F4A3C' }, { slug: 'accent', name: 'Clay', color: '#B5643F' },
    { slug: 'background', name: 'Cream', color: '#F4EFE6' }, { slug: 'surface', name: 'Sand', color: '#E4D8C3' },
    { slug: 'text', name: 'Ink', color: '#221E19' }, { slug: 'mist', name: 'Mist', color: '#cccccc' },
  ]),
  resolveAsset: (p) => p,
  md: null,
});

describe('tint ramp', () => {
  it('steps from the base toward white at 20% intervals, as the design draws it', () => {
    expect(TINT_STEPS).toEqual([0, 0.2, 0.4, 0.6, 0.8]);
    // Forest at 20% is #596E63 in the design.
    expect(tint('#2F4A3C', 0.2)).toBe('#596E63');
    expect(tint('#B5643F', 0.4)).toBe('#D3A28C');
  });

  it("ramps the brand's own colours, not the neutrals", () => {
    expect(tintColors(kit.colors).map((c) => c.name)).toEqual(['Forest', 'Clay', 'Sand']);
  });

  it('falls back to the first measurable colours when no role marks a brand colour', () => {
    const plain = buildDesignSystem({ wp: live([{ slug: 'mist', name: 'Mist', color: '#cccccc' }, { slug: 'fog', name: 'Fog', color: '#dddddd' }]), resolveAsset: (p) => p, md: null });
    expect(tintColors(plain.colors).map((c) => c.name)).toEqual(['Mist', 'Fog']);
  });
});

describe('roleName', () => {
  it('shows the role the way the token row does, and nothing when there is none', () => {
    expect(roleName(kit.colors[0])).toBe('Primary');
    expect(roleName({ slug: 'x', name: 'X', color: '#fff', role: null })).toBe('');
    // a colour named for its role needs no second label
    expect(roleName({ slug: 'primary', name: 'Primary', color: '#fff', role: 'primary' })).toBe('');
    expect(roleName({ slug: 'primary', name: 'primary', color: '#fff', role: 'primary' })).toBe('');
  });
});
