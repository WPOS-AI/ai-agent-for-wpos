import { describe, expect, it } from 'vitest';
import { parseBrandKitMd } from './brandKitMd';

const GUIDE = `---
name: Acme Home
version: 1.4
---
# Brand kit

## Colors
- Forest (primary): #2F4C3C | Buttons, nav, footer
- Clay (accent): #B8643F — Links, small accents
- Cream: #F4EFE6
- not a color line

## Typography
- Headings: Playfair Display (400, 700) | Headlines, quotes
- Body: Poppins | Body, buttons

## Logo
- Primary: logo/primary.svg (on light) | Light backgrounds
- Reversed: ![Reversed](logo/reversed.svg) (on dark)
Clear space: Space equal to the mark's height on every side.
Minimum size: 120px

### Incorrect usage
- Never recolor the mark
- Never stretch it

## Layout
- 12 column grid

## Icons
- Home: icons/home.svg
- Call
Search, Mail

## Recent changes
- Primary applied to 14 pages | 2h ago
- Icon set imported
`;

describe('parseBrandKitMd', () => {
  const md = parseBrandKitMd(GUIDE);

  it('reads the front matter', () => {
    expect(md.name).toBe('Acme Home');
    expect(md.version).toBe('1.4');
  });

  it('reads colours with their role, value and note, whichever separator the note uses', () => {
    expect(md.colors).toEqual([
      { name: 'Forest', role: 'primary', color: '#2F4C3C', note: 'Buttons, nav, footer' },
      { name: 'Clay', role: 'accent', color: '#B8643F', note: 'Links, small accents' },
      { name: 'Cream', role: undefined, color: '#F4EFE6', note: undefined },
    ]);
  });

  it('reads font families and drops the weight list from the name', () => {
    expect(md.fonts).toEqual([
      { name: 'Headings', family: 'Playfair Display', note: 'Headlines, quotes' },
      { name: 'Body', family: 'Poppins', note: 'Body, buttons' },
    ]);
  });

  it('reads logo variations, plain or as markdown images, with the surface they sit on', () => {
    expect(md.logo.variations).toEqual([
      { label: 'Primary', src: 'logo/primary.svg', on: 'light', note: 'Light backgrounds' },
      { label: 'Reversed', src: 'logo/reversed.svg', on: 'dark', note: undefined },
    ]);
  });

  it('reads the logo rules and the incorrect usage list', () => {
    expect(md.logo.clearSpace).toBe("Space equal to the mark's height on every side.");
    expect(md.logo.minSize).toBe('120px');
    expect(md.logo.incorrect).toEqual(['Never recolor the mark', 'Never stretch it']);
  });

  it('reads the grid, icons (a bullet, a bare name, a comma list) and the change log', () => {
    expect(md.columns).toBe(12);
    expect(md.icons).toEqual([{ name: 'Home', src: 'icons/home.svg' }, { name: 'Call', src: undefined }, { name: 'Search', src: undefined }, { name: 'Mail', src: undefined }]);
    expect(md.changes).toEqual([{ text: 'Primary applied to 14 pages', when: '2h ago' }, { text: 'Icon set imported' }]);
  });

  it('skips a line it cannot place instead of guessing', () => {
    expect(md.colors.some((c) => /not a color/.test(c.name))).toBe(false);
  });

  it('is empty for a document with no brand sections', () => {
    const empty = parseBrandKitMd('# Notes\n\nSome text.\n- a bullet\n');
    expect(empty.colors).toEqual([]);
    expect(empty.fonts).toEqual([]);
    expect(empty.logo.variations).toEqual([]);
    expect(empty.icons).toEqual([]);
    expect(empty.name).toBeUndefined();
  });

  it('copes with Windows line endings and a BOM', () => {
    const win = parseBrandKitMd('﻿' + GUIDE.replace(/\n/g, '\r\n'));
    expect(win.name).toBe('Acme Home');
    expect(win.colors).toHaveLength(3);
  });
});

describe('parseBrandKitMd bounds', () => {
  it('skips a line that is a pasted data URI instead of freezing on it', () => {
    const blob = 'data:image/svg+xml;base64,' + 'QUJD'.repeat(30_000);
    const started = Date.now();
    const parsed = parseBrandKitMd(`## Logo\n- Mark: ${blob}\n- Primary: logo/p.svg\n## Colors\n- Forest (primary): #2F4C3C`);
    expect(Date.now() - started).toBeLessThan(500);
    expect(parsed.logo.variations.map((v) => v.src)).toEqual(['logo/p.svg']);
    expect(parsed.colors[0].name).toBe('Forest');
  });

  it('survives a very long run of spaces', () => {
    const started = Date.now();
    parseBrandKitMd(`## Colors\n- Forest${' '.repeat(100_000)}(primary): #2F4C3C`);
    expect(Date.now() - started).toBeLessThan(500);
  });

  it('reads only the first thousands of lines of a runaway file', () => {
    const parsed = parseBrandKitMd('## Colors\n' + Array.from({ length: 9000 }, (_, i) => `- C${i}: #${(i % 4096).toString(16).padStart(3, '0')}`).join('\n'));
    expect(parsed.colors.length).toBeLessThanOrEqual(5000);
  });

  it('does not take a typo for a colour: #12345 and #1234567 are not CSS', () => {
    const parsed = parseBrandKitMd('## Colors\n- Five: #12345\n- Seven: #1234567\n- Good: #123456\n- Short: #abc\n- Alpha: #11223344');
    expect(parsed.colors.map((c) => c.name)).toEqual(['Good', 'Short', 'Alpha']);
  });
});

describe('parseBrandKitMd logo lines', () => {
  it('takes the file a line is about, with or without backticks, a link or an image', () => {
    const parsed = parseBrandKitMd('## Logo\n- Primary: logo/p.svg (on light)\n- Mark: `logo/m.svg`\n- Wide: ![wide](logo/w.png)\n- https://cdn.test/x.png');
    expect(parsed.logo.variations.map((v) => v.src)).toEqual(['logo/p.svg', 'logo/m.svg', 'logo/w.png', 'https://cdn.test/x.png']);
  });

  it('does not take a filename mentioned inside a sentence for a logo file', () => {
    const parsed = parseBrandKitMd('## Logo\n### Versions\n- Primary (full-colour): not yet supplied. The only file on the site, `logo-1.png` (media ID 5879), is corrupt and must be re-uploaded.\n- Reversed: not yet supplied.');
    expect(parsed.logo.variations).toEqual([]);
  });
});
