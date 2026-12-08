/**
 * Settings → Language dropdown: no bright white border when the trigger or the
 * search box is clicked.
 *
 * The global `button:focus` reset sets `border-color: inherit !important`, which
 * on the trigger takes the surrounding text colour (near white) the moment it is
 * clicked. The search box was pinned to its resting edge on focus, so it gave no
 * cue at all. Both now lift to the quiet `--border-input` edge, the convention
 * for fields in Settings; keyboard focus on the trigger keeps a thin line
 * (WCAG 2.4.7).
 *
 * A style contract over the real file: jsdom does not paint borders.
 */
import { describe, expect, it } from 'vitest';
import css from './globals.css?raw';

/** The declarations of the first rule whose selector list holds `selector` exactly (not as a prefix of a longer one). */
function ruleOf(selector: string): string {
  const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const m = new RegExp(`${escaped}\\s*[,{]`).exec(css);
  if (!m) throw new Error(`selector not found: ${selector}`);
  const open = css.indexOf('{', m.index);
  return css.slice(open + 1, css.indexOf('}', open));
}

const ROOTS = ['#wpos-chat-root', '#wpchat-next-root'];
const NO_COLOUR = /#[0-9a-fA-F]{3,8}\b|rgba?\(|\bwhite\b/i;

describe('language trigger focus', () => {
  for (const root of ROOTS) {
    for (const state of [':hover', ':focus', ':active', '[aria-expanded="true"]']) {
      it(`${root}: ${state} uses the quiet --border-input edge and no outline or shadow`, () => {
        const r = ruleOf(`${root} button.ewb-lang-trigger${state}`);
        expect(r).toContain('border-color: var(--border-input) !important;');
        expect(r).toContain('outline: none !important;');
        expect(r).toContain('box-shadow: none !important;');
        expect(r).not.toMatch(NO_COLOUR);
      });
    }

    it(`${root}: keyboard focus keeps a thin line from a token`, () => {
      const r = ruleOf(`${root} button.ewb-lang-trigger:focus-visible`);
      expect(r).toContain('outline: 1px solid var(--text-dim) !important;');
      expect(r).toContain('outline-offset: 0 !important;');
      expect(r).not.toMatch(NO_COLOUR);
    });
  }

  it('is more specific than the global reset that makes the border inherit, so it wins', () => {
    const reset = css.indexOf('#wpchat-next-root button:focus {');
    expect(reset).toBeGreaterThan(-1);
    expect(css.slice(reset, css.indexOf('}', reset))).toContain('border-color: inherit !important;');
    // reset: id + element + pseudo; ours adds a class, so it outranks it
    expect(css.indexOf('#wpchat-next-root button.ewb-lang-trigger:focus')).toBeGreaterThan(-1);
  });
});

describe('language search box focus', () => {
  it('lifts to --border-input on focus, after the resting rule so it wins', () => {
    const resting = css.indexOf('#wpos-portal-root .ewb-lang-search,');
    const lift = css.indexOf('#wpos-portal-root .ewb-lang-search:focus,\n#wpos-portal-root .ewb-lang-search:focus-visible {\n  border-color', resting);
    const liftCrlf = css.indexOf('#wpos-portal-root .ewb-lang-search:focus,\r\n#wpos-portal-root .ewb-lang-search:focus-visible {\r\n  border-color', resting);
    expect(resting).toBeGreaterThan(-1);
    expect(Math.max(lift, liftCrlf)).toBeGreaterThan(resting);
  });

  it('draws no ring, shadow or outline on focus', () => {
    const r = ruleOf('#wpos-portal-root .ewb-lang-search');
    expect(r).toContain('box-shadow: none !important;');
    expect(r).toContain('outline: none !important;');
    expect(r).not.toMatch(NO_COLOUR);
  });

  it('the focus edge is the field convention used across Settings', () => {
    // The LAST rule that names the focused search box is the one that wins.
    const at = css.lastIndexOf('#wpos-portal-root .ewb-lang-search:focus');
    const open = css.indexOf('{', at);
    const r = css.slice(open + 1, css.indexOf('}', open));
    expect(r).toContain('border-color: var(--border-input) !important;');
    expect(r).not.toMatch(NO_COLOUR);
  });
});
