/**
 * The prompt box shows when it has focus.
 *
 * Reported: clicking into the composer changed nothing. In the welcome state the real caret was set to transparent
 * (a decorative blinking bar stood in for it, focused or not) and no border, outline or shadow moved. So the field gave no
 * sign it was ready for typing. Now the real caret is always the browser's own (the text colour), the card's edge lifts
 * to the design system's quiet input edge on focus, and the decorative caret steps aside while the real one is active.
 *
 * Style/source contracts over the real files: jsdom does not paint borders or carets.
 */
import { describe, expect, it } from 'vitest';
import css from './globals.css?raw';
import chatInput from '../components/chat/ChatInput.tsx?raw';

function ruleOf(selector: string): string {
  const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const m = new RegExp(`${escaped}\\s*[,{]`).exec(css);
  if (!m) throw new Error(`selector not found: ${selector}`);
  const open = css.indexOf('{', m.index);
  return css.slice(open + 1, css.indexOf('}', open));
}

describe('composer focus state', () => {
  it('never hides the real caret', () => {
    expect(chatInput).not.toMatch(/caretColor/);
    expect(chatInput).not.toMatch(/caret-color/);
  });

  it('lifts the edge of the card to a grey you can actually see while the prompt box has focus (not white)', () => {
    const rule = ruleOf('.ewb-composer-card:focus-within');
    expect(rule).toMatch(/border-color:\s*var\(--border-composer-focus\)/);
    expect(rule).not.toMatch(/#fff|white|--text-primary|--text-dim/i);
  });

  it('the focus edge is clearly lighter than the resting edge in both themes (the old one was 9 steps of 255 apart)', () => {
    const hex = (name: string) => [...css.matchAll(new RegExp(`${name}:\\s*#([0-9A-Fa-f]{6})`, 'g'))].map((m) => parseInt(m[1].slice(0, 2), 16));
    const [dark, light] = hex('--border-composer-focus');
    const [restDark, restLight] = hex('--border-composer');
    expect(dark - restDark).toBeGreaterThanOrEqual(40);
    expect(restLight - light).toBeGreaterThanOrEqual(40);
  });

  it('the card and the field carry the classes the rules hang on', () => {
    expect(chatInput).toMatch(/'ewb-composer-card relative/);
    expect(chatInput).toMatch(/className="ewb-composer-field relative"/);
  });

  it('there is one caret, the real one: no stand-in beside an overlay, so it cannot change colour, size or place on focus', () => {
    expect(chatInput).not.toContain('ewb-fake-caret');
    expect(chatInput).not.toMatch(/animate-blink/);
    expect(chatInput).toContain("placeholder={welcomeMode ? typingPlaceholder : tr('composer.placeholder')}");
  });

  it('the caret is the browser default, i.e. the own text colour of the textarea (white), with no override', () => {
    expect(css).not.toMatch(/\.ewb-chat-input-textarea\s*\{[^}]*caret-color/);
    expect(chatInput).toMatch(/ewb-chat-input-textarea[^"]*text-white/);
  });
});
