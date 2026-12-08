/**
 * Design System / Branding kit: no bright white outline on hover or focus.
 *
 * Rows (.bk-surface): the hover edge used --G0-DM, a TEXT grey (#575757 in
 * dark). Next to the #222 resting edge it read as a white border around the
 * whole row. Bordered cards elsewhere step up to --border-input (#2b2b2b dark,
 * #D4D4D4 light); the rows now do the same.
 *
 * Fields (the search box and the Ask agent bar): focusing drew a 1.5px ring in
 * --G1-DM, another text grey. The app's own field convention (SettingsInputBox)
 * is a 1px edge that lifts to --border-input on focus; these now do the same,
 * with a transparent edge at rest so focusing never shifts the layout.
 *
 * A style contract over the real files: jsdom does not paint borders.
 */
import { describe, expect, it } from 'vitest';
import css from './globals.css?raw';
import view from '../components/panels/designSystem/DesignSystemView.tsx?raw';

/** The declarations of the rule whose selector list contains `selector`. */
function rule(selector: string): string {
  const at = css.indexOf(selector);
  if (at === -1) throw new Error(`selector not found: ${selector}`);
  const open = css.indexOf('{', at);
  return css.slice(open + 1, css.indexOf('}', open));
}

/** Every `--name: value` declared in the file for `name` (dark root first, light override later). */
function declared(name: string): string[] {
  return [...css.matchAll(new RegExp(`${name}:\\s*([^;]+);`, 'g'))].map((m) => m[1].trim());
}

const ROOTS = ['#wpos-chat-root', '#wpchat-next-root'];

describe('Branding kit row hover', () => {
  for (const root of ROOTS) {
    it(`${root}: the hover edge is --border-input, not a text grey`, () => {
      const hover = rule(`${root} button.bk-surface:hover`);
      expect(hover).toContain('border-color: var(--border-input) !important;');
      expect(hover).not.toMatch(/--G\d/);
    });

    it(`${root}: the hover rule paints no hard-coded colour`, () => {
      const hover = rule(`${root} button.bk-surface:hover`);
      expect(hover).not.toMatch(/#[0-9a-fA-F]{3,8}\b/);
      expect(hover).not.toMatch(/\b(white|#fff)\b/i);
      expect(hover).not.toMatch(/rgba?\(/);
    });

    it(`${root}: the resting edge is unchanged (--sidebar-border on --bg-elevated)`, () => {
      const base = rule(`${root} button.bk-surface`); // the first match is the base rule (comma-grouped with the other root)
      expect(base).toContain('background: var(--bg-elevated) !important;');
      expect(base).toContain('border: 1px solid var(--sidebar-border) !important;');
    });
  }

  it('--border-input exists for both dark and light, so hover follows the theme', () => {
    const values = declared('--border-input');
    expect(values.length).toBeGreaterThanOrEqual(2);
    expect(new Set(values).size).toBeGreaterThanOrEqual(2);
  });

  it('the hover edge is one quiet step above the resting edge, not a different brightness class', () => {
    // dark: resting #222222 -> hover #2b2b2b (the app's own input edge)
    expect(declared('--sidebar-border')[0].toLowerCase()).toBe('#222222');
    expect(declared('--border-input')[0].toLowerCase()).toBe('#2b2b2b');
  });
});

describe('Design System search and Ask agent fields', () => {
  /** The class lists of the two field wrappers (the search box and the Ask agent bar). */
  const wrappers = [...view.matchAll(/className="(flex items-center gap-2 h-(?:8|\[39px\])[^"]*bg-\[var\(--row-active\)\][^"]*)"/g)].map((m) => m[1]);

  it('finds both field wrappers', () => {
    expect(wrappers).toHaveLength(2);
  });

  it('focus lifts the edge to --border-input; no bright ring is drawn around the field', () => {
    for (const cls of wrappers) {
      expect(cls).toContain('focus-within:border-[var(--border-input)]');
      expect(cls).not.toMatch(/focus-within:shadow/);
      expect(cls).not.toMatch(/--G\d-DM/);
    }
  });

  it('keeps a transparent 1px edge at rest, so focusing never shifts the layout', () => {
    for (const cls of wrappers) {
      expect(cls).toMatch(/\bborder\b/);
      expect(cls).toContain('border-transparent');
    }
  });

  it('draws no focus ring anywhere in the panel from a text-grey token', () => {
    expect(view).not.toMatch(/focus[^"']*--G\d-DM/);
  });
});
