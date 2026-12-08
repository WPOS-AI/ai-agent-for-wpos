import { describe, expect, it } from 'vitest';
import { logoFormats, misuseTransform, splitMinSize } from './LogoPage';

describe('logoFormats', () => {
  it('names the file types the variations come in, once each', () => {
    expect(logoFormats(['/a/logo.svg', '/a/mark.png', '/a/logo-2.SVG?v=3'])).toBe('SVG + PNG');
  });

  it('is empty when no file has an extension', () => {
    expect(logoFormats(['/served/logo'])).toBe('');
    expect(logoFormats([])).toBe('');
  });
});

describe('splitMinSize', () => {
  it('splits the size from the note after it', () => {
    expect(splitMinSize('120px | Below this, use the mark')).toEqual({ size: '120px', note: 'Below this, use the mark' });
    expect(splitMinSize('120px')).toEqual({ size: '120px', note: '' });
  });
});

describe('misuseTransform', () => {
  it('draws the misuses it can and leaves the rest as text', () => {
    expect(misuseTransform('Never stretch the logo')?.transform).toContain('scaleX');
    expect(misuseTransform('Never rotate it')?.transform).toContain('rotate');
    expect(misuseTransform('Never recolor')?.filter).toContain('sepia');
    expect(misuseTransform('Never add effects')?.filter).toContain('drop-shadow');
    expect(misuseTransform('Never use on busy photos')).toBeNull();
  });
});
