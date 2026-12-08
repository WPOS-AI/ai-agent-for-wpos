/**
 * Only the composer mask fades text above the composer. The scroll-to-bottom
 * button used to add its own fade on top, and the two stacked into a dark band
 * that hid the last lines of a message whenever the arrow was showing.
 *
 * A style contract over the real files: jsdom does not paint gradients.
 */
import { describe, expect, it } from 'vitest';
import messageList from '../components/chat/MessageList.tsx?raw';
import chatArea from '../components/ChatArea.tsx?raw';
import css from './globals.css?raw';

/** The value of `--name` inside the block that starts at `selector`. */
function token(selector: string, name: string): string | undefined {
  const start = css.indexOf(selector);
  if (start === -1) return undefined;
  const block = css.slice(start, css.indexOf('\n}', start));
  return block.match(new RegExp(`${name}:\\s*([^;]+);`))?.[1].trim();
}

describe('the scroll-to-bottom button glass', () => {
  it('is painted only from the --glass-* tokens', () => {
    const at = css.indexOf('#wpchat-next-root button.ewb-scroll-bottom-btn {');
    const rule = css.slice(at, css.indexOf('}', at));
    expect(rule).toContain('background: var(--glass-bg) !important;');
    expect(rule).toContain('border: 1px solid var(--glass-border) !important;');
    expect(rule).toContain('box-shadow: var(--glass-shadow) !important;');
    expect(rule).toContain('backdrop-filter: var(--glass-blur) !important;');
    expect(rule).toContain('-webkit-backdrop-filter: var(--glass-blur) !important;');
  });

  it('the tokens exist for dark, and light flips fill, edge and shadow', () => {
    for (const name of ['--glass-bg', '--glass-border', '--glass-blur', '--glass-shadow']) {
      expect(token(':root {', name)).toBeTruthy();
    }
    const light = ':root[data-theme="light"] {';
    expect(token(light, '--glass-bg')).toContain('var(--surface-composer)');
    expect(token(light, '--glass-border')).not.toBe(token(':root {', '--glass-border'));
    expect(token(light, '--glass-shadow')).not.toBe(token(':root {', '--glass-shadow'));
  });

  it('keeps its glass on click, and keyboard focus still shows a line', () => {
    const at = css.indexOf('#wpchat-next-root button.ewb-scroll-bottom-btn:focus-visible {');
    expect(at).toBeGreaterThan(-1);
    const rule = css.slice(at, css.indexOf('}', at));
    expect(rule).toContain('outline: 1px solid var(--text-dim) !important;');
    expect(rule).toContain('box-shadow: var(--glass-shadow) !important;');
  });

  it('sits 24px above the composer', () => {
    const at = messageList.indexOf('{showScrollButton && (');
    const block = messageList.slice(at, messageList.indexOf('</button>', at));
    // ChatArea passes paddingBottom = composer stack height + 56; 56 - 32 = 24.
    expect(chatArea).toContain('<MessageList paddingBottom={inputHeight + 56}');
    expect(block).toContain('bottom: `${paddingBottom - 32}px`');
  });

  it('a click slides the chat down with the eased scroll, not a jump', () => {
    const at = messageList.indexOf('const scrollToBottom = () => {');
    expect(at).toBeGreaterThan(-1);
    const fn = messageList.slice(at, messageList.indexOf('\n  };', at));
    expect(fn).toContain('smoothScrollTo(container, target, SCROLL_TO_BOTTOM_MS)');
    // The scroll handlers must not re-show the button mid-slide.
    expect(fn).toContain('isScrollingToSlotRef.current = true');
    expect(fn).toContain('setScrollBtnLeaving(true)');
    // Reduced motion still jumps.
    expect(fn).toContain('prefers-reduced-motion: reduce');
    expect(fn).toContain('container.scrollTop = target');
  });

  it('a wheel or touch gesture mid-slide cancels the exit and brings the button back', () => {
    const at = messageList.indexOf('const releaseFollow = () => {');
    const fn = messageList.slice(at, messageList.indexOf('\n    };', at));
    expect(fn).toContain('cancelSmoothScroll(container)');
    expect(fn).toContain('clearTimeout(scrollBtnTimerRef.current)');
    expect(fn).toContain('setScrollBtnLeaving(false)');
    expect(fn).toContain('setShowScrollButton(true)');
  });

  it('the button slides down and fades out as it leaves, and takes no clicks', () => {
    expect(messageList).toContain("scrollBtnLeaving && 'ewb-scroll-bottom-btn--leaving'");
    const at = css.indexOf('#wpchat-next-root button.ewb-scroll-bottom-btn.ewb-scroll-bottom-btn--leaving {');
    expect(at).toBeGreaterThan(-1);
    const rule = css.slice(at, css.indexOf('}', at));
    expect(rule).toContain('animation: ewb-scroll-btn-down');
    expect(rule).toContain('pointer-events: none');
    expect(css).toMatch(/@keyframes ewb-scroll-btn-down \{\s*from \{ opacity: 1; transform: translate\(-50%, 0\); \}\s*to\s+\{ opacity: 0; transform: translate\(-50%, 14px\); \}/);
  });

  it('carries no Tailwind shadow that would fight the token', () => {
    const at = messageList.indexOf('{showScrollButton && (');
    const block = messageList.slice(at, messageList.indexOf('</button>', at));
    expect(block).not.toMatch(/\bshadow-(sm|md|lg|xl)\b/);
  });
});

describe('the fade above the composer', () => {
  it('the scroll-to-bottom button adds no fade of its own', () => {
    const at = messageList.indexOf('{showScrollButton && (');
    expect(at).toBeGreaterThan(-1);
    const block = messageList.slice(at, messageList.indexOf('</button>', at));
    expect(block).not.toContain('linear-gradient');
    expect(messageList).not.toContain("linear-gradient(to bottom, transparent, var(--surface-canvas) 70%)");
  });

  it('the composer mask keeps its fade, from the theme canvas', () => {
    const at = chatArea.indexOf('Masks messages scrolling behind the composer');
    expect(at).toBeGreaterThan(-1);
    const mask = chatArea.slice(at, chatArea.indexOf('/>', at));
    expect(mask).toContain('linear-gradient(to bottom, transparent 0, color-mix(in srgb, var(--surface-canvas) 55%, transparent) 44px, var(--surface-canvas) 84px)');
  });
});
