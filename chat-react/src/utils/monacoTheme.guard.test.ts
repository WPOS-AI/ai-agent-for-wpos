import { describe, it, expect } from 'vitest';

/**
 * No Monaco editor may be created with a hard-coded theme.
 *
 * Monaco's theme is GLOBAL: `monaco.editor.create(el, { theme })` switches
 * every editor on the page, not just the new one. The Site tree created its
 * four editors with `theme: 'wpos-dark'`, so opening anything in it put
 * all code on black in light mode, the Code viewer included. Editors must ask
 * wposMonacoTheme(), which follows the app's theme (and useTheme keeps
 * Monaco in step when the user toggles).
 *
 * A source scan, because the thing that broke is a literal in an options
 * object; rendering Monaco in jsdom proves nothing about it.
 */
const sources = import.meta.glob('../**/*.{ts,tsx}', {
  query: '?raw',
  import: 'default',
  eager: true,
}) as Record<string, string>;

describe('Monaco editor themes', () => {
  it('finds the source it is guarding', () => {
    expect(Object.keys(sources).some((p) => p.endsWith('SiteTreePanel.tsx'))).toBe(true);
  });

  it('never creates an editor with a hard-coded theme', () => {
    const offenders: string[] = [];
    for (const [path, src] of Object.entries(sources)) {
      if (path.endsWith('.test.ts') || path.endsWith('.test.tsx') || path.endsWith('loadMonaco.ts')) continue;
      src.split(/\r?\n/).forEach((line, i) => {
        if (/\btheme:\s*['"](wpos-dark|wpos-light|vs-dark|vs|hc-black)['"]/.test(line)) {
          offenders.push(`${path}:${i + 1}  ${line.trim()}`);
        }
      });
    }
    expect(offenders, 'use theme: wposMonacoTheme() instead').toEqual([]);
  });
});
