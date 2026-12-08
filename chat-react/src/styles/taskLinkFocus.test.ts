/**
 * The page card's actions ("Edit in Elementor", "Open"): no blue ring on click,
 * and hover states taken from the design system.
 *
 * Two things painted it: WordPress admin's own box-shadow focus box on any
 * link, and the app's global keyboard ring (`a:focus-visible`, a 2px blue
 * outline two pixels out), which shows again when focus is restored after a
 * link opened a new tab. The edge now stays still; keyboard focus keeps a thin
 * quiet line, the same one the annotation badge and the scroll button use.
 *
 * A style contract over the real file: jsdom does not paint outlines.
 */
import { describe, expect, it } from 'vitest';
import css from './globals.css?raw';
import card from '../components/chat/TaskOutputCard.tsx?raw';

/** The declarations of the first rule whose selector text contains `selector`. */
function rule(selector: string): string {
  const at = css.indexOf(selector);
  if (at === -1) throw new Error(`selector not found: ${selector}`);
  const open = css.indexOf('{', at);
  return css.slice(open + 1, css.indexOf('}', open));
}

/** The declarations of the rule whose selector list holds `selector` EXACTLY (not as a prefix of a longer selector). */
function ruleOf(selector: string): string {
  const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const m = new RegExp(`${escaped}\\s*[,{]`).exec(css);
  if (!m) throw new Error(`selector not found: ${selector}`);
  return rule(css.slice(m.index));
}

const ROOTS = ['#wpos-chat-root', '#wpchat-next-root'];

describe('card action focus', () => {
  for (const root of ROOTS) {
    it(`${root}: a click draws no outline or shadow`, () => {
      for (const state of ['focus', 'active']) {
        const r = rule(`${root} a.ewb-task-link:${state}`);
        expect(r).toContain('outline: none !important;');
        expect(r).toContain('box-shadow: none !important;');
      }
    });

    it(`${root}: keyboard focus keeps a thin quiet line from a design token`, () => {
      const r = rule(`${root} a.ewb-task-link:focus-visible`);
      expect(r).toContain('outline: 1px solid var(--text-dim) !important;');
      expect(r).toContain('outline-offset: 0 !important;');
      expect(r).toContain('box-shadow: none !important;');
      expect(r).not.toMatch(/#[0-9a-fA-F]{3,8}\b|rgba?\(/);
    });
  }

  it('is more specific than the global blue keyboard ring, so it wins', () => {
    // global: `#root a:focus-visible` (1 id, 1 element, 1 pseudo); this adds a class.
    const global = css.indexOf('#wpchat-next-root a:focus-visible,');
    const scoped = css.indexOf('#wpchat-next-root a.ewb-task-link:focus-visible');
    expect(global).toBeGreaterThan(-1);
    expect(scoped).toBeGreaterThan(-1);
    expect(css.slice(global, css.indexOf('}', global))).toContain('rgba(59, 143, 212, 0.7)');
  });
});

describe('card action hover', () => {
  for (const root of ROOTS) {
    it(`${root}: "Open" takes the .pb-chat-review fill and hover (the rule used to cover buttons only)`, () => {
      expect(ruleOf(`${root} a.pb-chat-review`)).toContain('background-color: var(--surface-hover) !important;');
      expect(ruleOf(`${root} a.pb-chat-review:hover`)).toContain('background-color: var(--border-input) !important;');
    });

    it(`${root}: "Edit in Elementor" hovers with the list-row hover and brighter text`, () => {
      const r = rule(`${root} a.ewb-task-link:not(.pb-chat-review):hover`);
      expect(r).toContain('background-color: var(--row-hover) !important;');
      expect(r).toContain('color: var(--text-primary) !important;');
    });

    it(`${root}: hover paints only design-system tokens`, () => {
      for (const sel of [`${root} a.pb-chat-review:hover`, `${root} a.ewb-task-link:not(.pb-chat-review):hover`]) {
        expect(rule(sel)).not.toMatch(/#[0-9a-fA-F]{3,8}\b|rgba?\(|\bwhite\b/i);
      }
    });
  }

  it('the existing button rule for .pb-chat-review is kept (Playbook card)', () => {
    expect(ruleOf('#wpchat-next-root button.pb-chat-review')).toContain('background-color: var(--surface-hover) !important;');
    expect(ruleOf('#wpchat-next-root button.pb-chat-review:hover')).toContain('background-color: var(--border-input) !important;');
  });

  it('every hover token exists for dark and light, so hover follows the theme', () => {
    for (const token of ['--surface-hover', '--border-input', '--row-hover', '--text-primary']) {
      const values = [...css.matchAll(new RegExp(`${token}:\\s*([^;]+);`, 'g'))].map((m) => m[1].trim());
      expect(new Set(values).size, `${token} should differ between dark and light`).toBeGreaterThanOrEqual(2);
    }
  });

  it('both actions fade their change (transition-colors) and carry the shared class', () => {
    const anchors = [...card.matchAll(/<a [^>]*className="([^"]*ewb-task-link[^"]*)"/g)].map((m) => m[1]);
    expect(anchors).toHaveLength(2);
    for (const cls of anchors) expect(cls).toContain('transition-colors');
  });
});
