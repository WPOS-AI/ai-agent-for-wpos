import { afterEach, describe, expect, it } from 'vitest';
import {
  alignToInlineEnd, appDirection, applyAppDirection, arrowKeyStep, getDirection, inlineStartPercent, inlineX, isRtl,
  PORTAL_ROOT_ID, portalRoot, resolveDirection, subscribeAppDirection, wordpressDirection,
} from './direction';

afterEach(() => {
  document.body.innerHTML = '';
  document.documentElement.removeAttribute('dir');
  delete (window as { wposConfig?: unknown }).wposConfig;
});

describe('getDirection', () => {
  it('defaults to ltr when nothing declares a direction', () => {
    expect(getDirection()).toBe('ltr');
    expect(isRtl()).toBe(false);
  });

  it('reads the app root dir set by ReactChatPage', () => {
    document.body.innerHTML = '<div id="wpos-chat-root" dir="rtl"><span id="x"></span></div>';
    expect(getDirection()).toBe('rtl');
    expect(isRtl(document.getElementById('x'))).toBe(true);
  });

  it('lets a nested dir="ltr" island (code, URLs) win over the rtl root', () => {
    document.body.innerHTML = '<div id="wpos-chat-root" dir="rtl"><pre dir="ltr"><code id="c"></code></pre></div>';
    expect(getDirection(document.getElementById('c'))).toBe('ltr');
  });

  it('resolves a portaled node (outside the root) through <html dir>', () => {
    document.documentElement.setAttribute('dir', 'rtl');
    document.body.innerHTML = '<div id="portal"></div>';
    expect(getDirection(document.getElementById('portal'))).toBe('rtl');
  });

  it('falls back to the localized config before the root exists', () => {
    (window as { wposConfig?: unknown }).wposConfig = { textDirection: 'rtl' };
    expect(getDirection()).toBe('rtl');
  });

  it('ignores garbage dir values', () => {
    document.body.innerHTML = '<div id="wpos-chat-root" dir="sideways"></div>';
    expect(getDirection()).toBe('ltr');
  });
});

describe('inlineStartPercent', () => {
  const rect = { left: 100, right: 1100, width: 1000 };
  it('measures from the left edge in ltr', () => {
    expect(inlineStartPercent(400, rect, 'ltr')).toBe(30);
  });
  it('measures from the right edge in rtl, so dragging left widens the first column', () => {
    expect(inlineStartPercent(400, rect, 'rtl')).toBe(70);
    expect(inlineStartPercent(300, rect, 'rtl')).toBeGreaterThan(inlineStartPercent(400, rect, 'rtl'));
  });
  it('is 0 for a collapsed rect', () => {
    expect(inlineStartPercent(10, { left: 0, right: 0, width: 0 }, 'rtl')).toBe(0);
  });
});

describe('arrowKeyStep', () => {
  it('ArrowRight is next in ltr and previous in rtl', () => {
    expect(arrowKeyStep('ArrowRight', 'ltr')).toBe(1);
    expect(arrowKeyStep('ArrowRight', 'rtl')).toBe(-1);
  });
  it('ArrowLeft is previous in ltr and next in rtl', () => {
    expect(arrowKeyStep('ArrowLeft', 'ltr')).toBe(-1);
    expect(arrowKeyStep('ArrowLeft', 'rtl')).toBe(1);
  });
  it('ignores other keys', () => {
    expect(arrowKeyStep('ArrowUp', 'rtl')).toBe(0);
  });
});

describe('alignToInlineEnd', () => {
  const anchor = { left: 300, right: 400 };
  it('aligns the popover right edge to the anchor right edge in ltr', () => {
    expect(alignToInlineEnd(anchor, 116, 'ltr', 1000)).toBe(284);
  });
  it('aligns the popover left edge to the anchor left edge in rtl', () => {
    expect(alignToInlineEnd(anchor, 116, 'rtl', 1000)).toBe(300);
  });
  it('keeps the popover on screen', () => {
    expect(alignToInlineEnd({ left: 950, right: 990 }, 116, 'rtl', 1000)).toBe(884);
    expect(alignToInlineEnd({ left: 0, right: 40 }, 116, 'ltr', 1000)).toBe(0);
  });
});

describe('inlineX', () => {
  it('keeps the distance in ltr and negates it in rtl', () => {
    expect(inlineX(16)).toBe(16);
    document.body.innerHTML = '<div id="wpos-chat-root" dir="rtl"></div>';
    expect(inlineX(16)).toBe(-16);
  });
});

describe('Settings → Language direction store', () => {
  it('resolveDirection: a forced choice wins, auto follows WordPress', () => {
    expect(resolveDirection('rtl', 'ltr')).toBe('rtl');
    expect(resolveDirection('ltr', 'rtl')).toBe('ltr');
    expect(resolveDirection('auto', 'rtl')).toBe('rtl');
    expect(resolveDirection('auto', 'ltr')).toBe('ltr');
    expect(resolveDirection('sideways', 'rtl')).toBe('rtl');
    expect(resolveDirection(undefined, 'ltr')).toBe('ltr');
  });

  it('wordpressDirection reads the localized WordPress direction, not the app one', () => {
    document.body.innerHTML = '<div id="wpos-chat-root" dir="rtl"></div>';
    (window as { wposConfig?: unknown }).wposConfig = { wpTextDirection: 'ltr', textDirection: 'rtl' };
    expect(wordpressDirection()).toBe('ltr');
  });

  it('portalRoot carries the app direction, not <html dir>', () => {
    document.documentElement.setAttribute('dir', 'ltr');
    document.body.innerHTML = '<div id="wpos-chat-root" dir="rtl"></div>';
    const el = portalRoot();
    expect(el.id).toBe(PORTAL_ROOT_ID);
    expect(el.getAttribute('dir')).toBe('rtl');
    expect(portalRoot()).toBe(el);
  });

  it('portalRoot recreates itself after <body> is wiped', () => {
    const first = portalRoot();
    document.body.innerHTML = '';
    const second = portalRoot();
    expect(second).not.toBe(first);
    expect(second.isConnected).toBe(true);
  });

  it('applyAppDirection flips the root, the portal root and the config, and notifies', () => {
    document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
    (window as { wposConfig?: { textDirection?: string } }).wposConfig = { textDirection: 'ltr' };
    const portal = portalRoot();
    const seen: string[] = [];
    const off = subscribeAppDirection(() => seen.push(appDirection()));
    applyAppDirection('rtl');
    expect(document.getElementById('wpos-chat-root')!.getAttribute('dir')).toBe('rtl');
    expect(portal.getAttribute('dir')).toBe('rtl');
    expect((window as { wposConfig?: { textDirection?: string } }).wposConfig!.textDirection).toBe('rtl');
    expect(seen).toEqual(['rtl']);
    off();
    applyAppDirection('ltr');
    expect(seen).toEqual(['rtl']);
  });
});
