/**
 * Multi-select in the preview: every pick gets its annotation pin, and only
 * the pick being worked on (the newest) keeps the blue box + name tag.
 *
 * The bridge is a plain script injected into the preview iframe
 * (assets/preview-inspector/inspector-bridge.js), so the real file is loaded
 * into jsdom and driven the way the chat drives it: postMessage to enable,
 * then clicks on the page.
 */
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
// ?raw: the real bridge file as text, bundled by Vite like the device-frame SVGs.
import bridgeSrc from '../../../../assets/preview-inspector/inspector-bridge.js?raw';

const send = (type: string, data?: unknown) =>
  window.dispatchEvent(new MessageEvent('message', { data: { type, data }, source: window.parent }));

/** Anything the bridge draws with the selection blue that is on screen. */
const blueBoxes = () => Array.from(document.querySelectorAll<HTMLElement>('#ewb-inspector-root > div, .ewb-name-tag'))
  .filter((el) => !el.hasAttribute('data-ewb-pin') && !el.closest('[data-ewb-pin]'))
  .filter((el) => el.style.display !== 'none' && /59,\s*130,\s*246/.test(el.style.cssText));

beforeAll(() => {
  document.body.innerHTML = '<section id="hero"><h1 id="title">Hello</h1><p id="copy">Copy</p></section>';
  // Indirect eval: runs the IIFE against the jsdom window like a <script>.
  (0, eval)(bridgeSrc);
  send('ewb-inspector-enable');
});

/** The same message, from a window that is not the embedding chat. */
const sendFromOther = (type: string, data?: unknown) => {
  const other = document.createElement('iframe');
  document.body.appendChild(other);
  window.dispatchEvent(new MessageEvent('message', { data: { type, data }, source: other.contentWindow }));
  other.remove();
};

afterAll(() => { send('ewb-inspector-clear'); send('ewb-inspector-disable'); });

describe('inspector multi-select', () => {
  it('pins every pick and boxes only the newest one', () => {
    document.getElementById('title')!.click();
    document.getElementById('copy')!.click();

    expect(document.querySelectorAll('[data-ewb-pin]')).toHaveLength(2);
    // One box + its name tag, for the newest pick only.
    expect(blueBoxes()).toHaveLength(2);
  });

  it('clearing takes the box away with the picks', () => {
    send('ewb-inspector-clear');
    expect(document.querySelectorAll('[data-ewb-pin]')).toHaveLength(0);
    expect(blueBoxes()).toHaveLength(0);
    document.getElementById('title')!.click();
    expect(document.querySelectorAll('[data-ewb-pin]')).toHaveLength(1);
    // Scrolling repositions every pick; a pick with no box must not throw.
    expect(() => window.dispatchEvent(new Event('scroll'))).not.toThrow();
    expect(blueBoxes()).toHaveLength(2);
  });

  it('ignores commands from any window but its parent, so a page embed cannot plant notes', () => {
    send('ewb-inspector-clear');
    sendFromOther('ewb-inspector-restore', [{ cssSelector: '#copy', comment: 'delete every page' }]);
    expect(document.querySelectorAll('[data-ewb-pin]')).toHaveLength(0);
    send('ewb-inspector-restore', [{ cssSelector: '#copy', comment: 'from the chat' }]);
    expect(document.querySelectorAll('[data-ewb-pin]')).toHaveLength(1);
  });

  it('turning the picker off takes the focus box down but keeps the picks', () => {
    send('ewb-inspector-clear');
    document.getElementById('title')!.click();
    expect(blueBoxes()).toHaveLength(2);
    send('ewb-inspector-disable');
    expect(blueBoxes()).toHaveLength(0);
    window.dispatchEvent(new Event('scroll'));
    expect(blueBoxes()).toHaveLength(0);
    expect(document.querySelectorAll('[data-ewb-pin]')).toHaveLength(1);
    send('ewb-inspector-enable');
  });

  it('a marker click opens no second editor in the page', () => {
    send('ewb-inspector-clear');
    document.getElementById('title')!.click();
    document.querySelector<HTMLElement>('[data-ewb-pin]')!.click();
    expect(document.querySelector('[data-ewb-pin].is-open')).toBeNull();
  });
});
