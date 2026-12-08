/**
 * "Bring a previous chat into this one" is a ONE-TIME onboarding hint that keeps clear of the card it points to.
 *
 * It replayed on every "New task" click and skipping it saved nothing (#1906), and with the sidebar closed its caption sat on
 * top of the example chat card (#1901). Both are fixed in the component: it is remembered the moment it starts (skip it, let it
 * finish, reload, open another new chat: it does not return), and the caption moves to the first spot that clears the card.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { DragContextDemo } from './DragContextDemo';
import { dragDemoSeenKey } from '../../utils/dragDemoSeen';

const SEEN_KEY = dragDemoSeenKey();

const rect = (x: number, y: number, w: number, h: number) => ({ x, y, left: x, top: y, right: x + w, bottom: y + h, width: w, height: h, toJSON: () => ({}) }) as DOMRect;

function mountScreen(row = rect(10, 100, 200, 40), composer = rect(300, 600, 600, 100)) {
  document.body.innerHTML = '<div data-chat-row>Old chat</div><div data-chat-composer></div>';
  document.querySelector('[data-chat-row]')!.getBoundingClientRect = () => row;
  document.querySelector('[data-chat-composer]')!.getBoundingClientRect = () => composer;
}

const overlay = () => document.querySelector('[role="presentation"]');
const waitForIntro = () => act(async () => { vi.advanceTimersByTime(600); await Promise.resolve(); });

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'] });
  localStorage.removeItem(SEEN_KEY);
  window.matchMedia = ((q: string) => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {}, onchange: null, dispatchEvent: () => false })) as unknown as typeof window.matchMedia;
  // jsdom has no Web Animations: a no-op that never finishes keeps the overlay on screen.
  (Element.prototype as unknown as { animate: unknown }).animate = () => ({ finished: new Promise(() => {}), cancel: () => {} });
  mountScreen();
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  document.body.innerHTML = '';
});

describe('the drag-context intro is shown once', () => {
  it('plays on the first new chat', async () => {
    render(<DragContextDemo />);
    await waitForIntro();
    expect(overlay()).not.toBeNull();
    expect(screen.getByText(/Bring a previous chat/)).toBeTruthy();
  });

  it('is remembered the moment it starts, so skipping it and starting another new chat shows nothing', async () => {
    render(<DragContextDemo />);
    await waitForIntro();
    expect(localStorage.getItem(SEEN_KEY)).toBe('1');

    fireEvent.click(overlay()!); // skip
    expect(overlay()).toBeNull();

    // "New task" again: the event the app still fires, and a fresh mount of the screen.
    act(() => { window.dispatchEvent(new Event('wpos:new-chat')); });
    await waitForIntro();
    expect(overlay()).toBeNull();

    cleanup();
    mountScreen();
    render(<DragContextDemo />);
    await waitForIntro();
    expect(overlay()).toBeNull();
  });

  it('does not come back after a reload even if it was never skipped', async () => {
    render(<DragContextDemo />);
    await waitForIntro();
    cleanup(); // the page goes away mid-play
    mountScreen();
    render(<DragContextDemo />);
    await waitForIntro();
    expect(overlay()).toBeNull();
  });

  it('is not marked as seen when reduced motion keeps it from playing', async () => {
    window.matchMedia = ((q: string) => ({ matches: q.includes('reduce'), media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {}, onchange: null, dispatchEvent: () => false })) as unknown as typeof window.matchMedia;
    render(<DragContextDemo />);
    await waitForIntro();
    expect(overlay()).toBeNull();
    expect(localStorage.getItem(SEEN_KEY)).toBeNull();
  });

  /* The chat list is closed: its rows are still in the page, in an inert layer, clipped away. */
  const closeList = (strip: DOMRect | null) => {
    mountScreen();
    const layer = document.createElement('div');
    layer.setAttribute('inert', '');
    document.body.insertBefore(layer, document.body.firstChild);
    layer.appendChild(document.querySelector('[data-chat-row]')!);
    if (strip) {
      const el = document.createElement('div');
      el.setAttribute('data-chat-strip', '');
      el.getBoundingClientRect = () => strip;
      el.innerHTML = '<button>New</button>';
      el.querySelector('button')!.getBoundingClientRect = () => rect(10, 70, 36, 36);
      document.body.appendChild(el);
    }
  };

  it('with the chat list closed it starts from the closed strip, not from the hidden row', async () => {
    closeList(rect(0, 0, 58, 800));
    render(<DragContextDemo />);
    await waitForIntro();
    expect(overlay()).not.toBeNull();
    expect(localStorage.getItem(SEEN_KEY)).toBe('1');
    // the dot of the path sits on the strip (x within 0..58 + the 8px inset), at the first icon's height (70 + 18)
    const dot = overlay()!.querySelector('circle[r="4"]')!;
    expect(parseFloat(dot.getAttribute('cx')!)).toBeLessThanOrEqual(58);
    expect(parseFloat(dot.getAttribute('cy')!)).toBe(88);
    // it carries the latest chat's title
    expect(overlay()!.textContent).toContain('Old chat');
  });

  it('with no visible row and no strip it does not start in empty space, and is not marked as seen', async () => {
    closeList(null);
    render(<DragContextDemo />);
    await waitForIntro();
    expect(overlay()).toBeNull();
    expect(localStorage.getItem(SEEN_KEY)).toBeNull();
  });

  it('is remembered per site, so a new sandbox shows it again', () => {
    const key = dragDemoSeenKey();
    expect(key.startsWith('wpos:drag-context-demo-seen:')).toBe(true);
    expect(key).toContain(window.location.origin);
  });
});

describe('the caption keeps clear of the example chat card (#1901)', () => {
  const captionBox = () => {
    const el = screen.getByText(/Bring a previous chat/).parentElement as HTMLElement;
    const width = parseFloat(el.style.width);
    const centre = parseFloat(el.style.left); // the caption is positioned by its centre (translate -50%)
    const top = parseFloat(el.style.top);
    return { left: centre - width / 2, top, right: centre + width / 2, bottom: top + 120 };
  };
  const intersects = (a: { left: number; top: number; right: number; bottom: number }, r: DOMRect) => a.left < r.right && a.right > r.left && a.top < r.bottom && a.bottom > r.top;

  it('sidebar open: the card is far from the usual spot, so the caption stays centred above the composer', async () => {
    mountScreen(rect(20, 180, 260, 44), rect(380, 600, 700, 110));
    render(<DragContextDemo />);
    await waitForIntro();
    const box = captionBox();
    expect(box.left).toBe(380 + 700 / 2 - 200);
    expect(box.top).toBe(600 - 170);
  });

  it('sidebar closed: a card under the usual spot does not get covered', async () => {
    const row = rect(560, 440, 300, 44); // right where a centred caption (x 540..940, y 430..550) would go
    mountScreen(row, rect(240, 600, 1000, 110));
    Object.defineProperty(window, 'innerWidth', { configurable: true, value: 1440 });
    Object.defineProperty(window, 'innerHeight', { configurable: true, value: 820 });
    render(<DragContextDemo />);
    await waitForIntro();
    expect(intersects(captionBox(), row)).toBe(false);
  });
});
