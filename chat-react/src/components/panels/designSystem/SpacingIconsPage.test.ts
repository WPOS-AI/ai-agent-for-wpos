import { describe, expect, it } from 'vitest';
import { House, Phone, Shapes } from 'lucide-react';
import type { KitLength } from '../../../utils/designSystem/designSystem';
import { barPx, iconFor, layoutPx, radiusTag, stepLabel } from './SpacingIconsPage';

const len = (size: string, px: number | null, name = 'X'): KitLength => ({ slug: 'x', name, size, px });

describe('iconFor', () => {
  it('maps the icon names a guide lists, case and spacing aside', () => {
    expect(iconFor('Home')).toBe(House);
    expect(iconFor('CALL')).toBe(Phone);
    expect(iconFor('Call us')).toBe(Phone);
  });

  it('gives a name it does not know a neutral glyph, never a wrong one', () => {
    expect(iconFor('Zorbulate')).toBe(Shapes);
    expect(iconFor('')).toBe(Shapes);
  });
});

describe('radiusTag', () => {
  it('prints whole pixels, and "pill" for a pill-sized step', () => {
    expect(radiusTag(len('8px', 8), 'pill')).toBe('r8');
    expect(radiusTag(len('0.75rem', 12), 'pill')).toBe('r12');
    expect(radiusTag(len('9999px', 9999), 'pill')).toBe('pill');
    expect(radiusTag(len('50%', null), 'pill')).toBe('50%');
  });
});

describe('stepLabel and layoutPx', () => {
  it('shows a measurable step in pixels and the rest as written', () => {
    expect(stepLabel(len('1.5rem', 24))).toBe('24');
    // a clamp() is too long for the label column: the step's own slug stands in for it
    expect(stepLabel({ slug: '50', name: 'Regular', size: 'clamp(30px, 5vw, 50px)', px: null })).toBe('50');
    expect(stepLabel({ slug: '', name: '', size: 'clamp(1rem,2vw,3rem)', px: null })).toBe('clamp(1rem,2vw,3rem)');
    expect(barPx(len('clamp(30px, 5vw, 50px)', null))).toBe(50);
    expect(barPx(len('clamp(1rem, 2vw, 3rem)', null))).toBe(48);
    expect(barPx(len('calc(1rem + 2vw)', null))).toBeNull();
    expect(barPx(len('8px', 8))).toBe(8);
    expect(layoutPx('1200px')).toBe(1200);
    expect(layoutPx('75rem')).toBe(1200);
    expect(layoutPx('')).toBeNull();
    expect(layoutPx('min(90vw, 1200px)')).toBeNull();
  });
});
