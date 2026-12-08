/**
 * The composer's "N annotations" badge keeps a light grey in light mode,
 * default and hover alike, and the selected-element tags above it are painted
 * with that exact same fill (--annotation-badge-bg). Dark mode keeps its exact
 * old values.
 *
 * A style contract over the real files: the badge is CSS-driven, and jsdom
 * does not compute :hover or filter.
 */
import { describe, expect, it } from 'vitest';
// ?raw: the real files as text, the way the inspector-bridge tests load theirs.
import css from './globals.css?raw';
import input from '../components/chat/ChatInput.tsx?raw';

/** The value of `--name` inside the block that starts at `selector`. */
function token(selector: string, name: string): string | undefined {
  const start = css.indexOf(selector);
  if (start === -1) return undefined;
  const block = css.slice(start, css.indexOf('\n}', start));
  return block.match(new RegExp(`${name}:\\s*([^;]+);`))?.[1].trim();
}

/** The text of `src` from `start` up to `end`. Throws when either anchor is
 *  missing, so a renamed anchor fails here by name instead of slicing to the
 *  end of the file and failing on unrelated markup. */
function between(src: string, start: string, end: string): string {
  const from = src.indexOf(start);
  if (from === -1) throw new Error(`anchor not found: ${start}`);
  const to = src.indexOf(end, from);
  if (to === -1) throw new Error(`anchor not found after ${start}: ${end}`);
  return src.slice(from, to);
}

describe('the annotation badge', () => {
  it('in light mode: its own light grey, unchanged on hover', () => {
    const light = ':root[data-theme="light"] {';
    expect(token(light, '--annotation-badge-bg')).toBe('#EAEAEA');
    expect(token(light, '--annotation-badge-hover-filter')).toBe('none');
  });

  it('the selected-element tags share the badge fill exactly, hover fade included', () => {
    // Ends at the tag's remove button, marked with a data attribute so the
    // range doesn't hang on a code comment.
    const tag = between(input, 'selectedElements.map((el, i)', 'data-annotation-remove');
    expect(tag).toContain("backgroundColor: 'var(--annotation-badge-bg)'");
    expect(tag).toContain('linear-gradient(270deg, var(--annotation-badge-bg) 0%, var(--annotation-badge-bg) 42%');
    expect(tag).not.toContain('var(--border-input)');
  });

  it('in dark mode: the exact values it had', () => {
    expect(token(':root {', '--annotation-badge-bg')).toBe(token(':root {', '--border-input'));
    expect(token(':root {', '--annotation-badge-hover-filter')).toBe('brightness(1.1)');
  });

  it('keyboard focus shows as a thin line on its edge, not the ring that read as a shadow', () => {
    const at = css.indexOf('[role="button"].ewb-annotation-badge:focus-visible {');
    expect(at).toBeGreaterThan(-1);
    const rule = css.slice(at, css.indexOf('}', at));
    // Some focus style must exist (WCAG 2.4.7)…
    expect(rule).toMatch(/outline: 1px solid var\(--text-dim\) !important;/);
    expect(rule).not.toMatch(/outline: none/);
    // …but no offset halo and no shadow.
    expect(rule).toMatch(/outline-offset: 0 !important;/);
    expect(rule).toMatch(/box-shadow: none !important;/);
  });

  it('is painted from those tokens', () => {
    expect(css).toMatch(/\.ewb-annotation-badge \{\s*background-color: var\(--annotation-badge-bg\);/);
    expect(css).toMatch(/\.ewb-annotation-badge:hover \{\s*filter: var\(--annotation-badge-hover-filter\);/);
    const badge = between(input, 'ewb-annotation-badge', "'annotation' : 'annotations'");
    expect(badge).toContain('className="ewb-annotation-badge');
    expect(badge).not.toMatch(/hover:brightness|backgroundColor: 'var\(--border-input\)'/);
  });
});
