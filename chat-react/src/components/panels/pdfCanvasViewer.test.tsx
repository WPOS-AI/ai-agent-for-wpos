/**
 * Reading a PDF should not freeze the tab.
 *
 * Two things in this viewer made it do exactly that, and a customer hit both on
 * a long document ("keeps freezing trying to read PDFs", plugin 2.3.1).
 *
 * The worker came from a CDN. pdf.js does not fail loudly when it cannot fetch
 * its worker — it silently falls back to a "fake worker" that parses and
 * renders on the MAIN THREAD, so any site whose admin blocks the CDN (a CSP, a
 * security plugin, a proxy, an ad blocker) froze the tab on every PDF with
 * nothing in the console to explain it. The package is a dependency already, so
 * the worker is a file we ship — same origin, no network round trip, and off
 * the main thread every time.
 *
 * And `visible` was a one-way latch: set true when a page neared the viewport,
 * never set back. Every page the reader passed kept a full-resolution bitmap
 * for the life of the panel — about 14 MB per Letter page at the capped 2x DPR
 * — so a long PDF walked the tab into memory exhaustion, worse the further you
 * read. A page that scrolls out of range now gives its pixels back, keeping its
 * CSS box so the scroll column does not move.
 */

import * as React from 'react';
import { render, waitFor, cleanup } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const pdfjs = vi.hoisted(() => {
  const GlobalWorkerOptions = { workerSrc: '' };
  const render = vi.fn(() => ({ promise: Promise.resolve(), cancel: () => {} }));
  const page = {
    getViewport: ({ scale }: { scale: number }) => ({ width: 800 * scale, height: 1000 * scale }),
    render,
  };
  return {
    GlobalWorkerOptions,
    render,
    getDocument: vi.fn(() => ({
      promise: Promise.resolve({
        numPages: 2,
        getPage: vi.fn(async () => page),
        destroy: vi.fn(),
      }),
    })),
  };
});

vi.mock('pdfjs-dist', () => ({
  version: '5.6.205',
  GlobalWorkerOptions: pdfjs.GlobalWorkerOptions,
  getDocument: pdfjs.getDocument,
}));

import { PdfCanvasViewer } from './PdfCanvasViewer';

/* The component only paints a page the IntersectionObserver reports as near the
   viewport, so the test drives that observer directly — being scrolled away
   from is the whole subject here. */
let observerCallbacks: Array<(entries: Array<{ isIntersecting: boolean }>) => void> = [];
const setPagesVisible = (isIntersecting: boolean) => {
  for (const cb of observerCallbacks) cb([{ isIntersecting }]);
};

let clientWidthSpy: PropertyDescriptor | undefined;
let realGetContext: typeof HTMLCanvasElement.prototype.getContext;

beforeEach(() => {
  observerCallbacks = [];
  pdfjs.render.mockClear();

  class FakeIntersectionObserver {
    constructor(cb: (entries: Array<{ isIntersecting: boolean }>) => void) {
      observerCallbacks.push(cb);
    }
    observe() {}
    unobserve() {}
    disconnect() {}
    takeRecords() { return []; }
  }
  vi.stubGlobal('IntersectionObserver', FakeIntersectionObserver);

  class FakeResizeObserver {
    observe() {}
    unobserve() {}
    disconnect() {}
  }
  vi.stubGlobal('ResizeObserver', FakeResizeObserver);

  // jsdom has no layout, and a zero-width scroller means a zero render scale —
  // which short-circuits painting before any of this is exercised.
  clientWidthSpy = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'clientWidth');
  Object.defineProperty(HTMLElement.prototype, 'clientWidth', {
    configurable: true,
    get: () => 900,
  });

  // ...and no canvas backend, so the paint path bails at getContext().
  realGetContext = HTMLCanvasElement.prototype.getContext;
  HTMLCanvasElement.prototype.getContext = vi.fn(() => ({})) as unknown as typeof HTMLCanvasElement.prototype.getContext;
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  if (clientWidthSpy) Object.defineProperty(HTMLElement.prototype, 'clientWidth', clientWidthSpy);
  HTMLCanvasElement.prototype.getContext = realGetContext;
});

describe('PdfCanvasViewer', () => {
  it('runs pdf.js off a worker it ships, never a CDN', async () => {
    render(<PdfCanvasViewer url="https://api.example.com/serve/doc.pdf" />);

    await waitFor(() => expect(pdfjs.GlobalWorkerOptions.workerSrc).toBeTruthy());

    const src = pdfjs.GlobalWorkerOptions.workerSrc;
    expect(src).not.toMatch(/jsdelivr|unpkg|cdnjs/i);
    expect(src).toMatch(/pdf\.worker/);
  });

  it('gives a page its pixels back once it scrolls out of range', async () => {
    const { container } = render(<PdfCanvasViewer url="https://api.example.com/serve/doc.pdf" />);

    // Both pages measured, both mounted with space reserved.
    await waitFor(() => expect(container.querySelectorAll('canvas').length).toBe(2));
    const canvas = container.querySelector('canvas') as HTMLCanvasElement;
    const reservedWidth = canvas.style.width;
    expect(reservedWidth).not.toBe('');

    /* Wait for pdf.js to actually paint both pages. An unpainted canvas already
       reports the HTML default 300×150, so `width > 0` alone passes before the
       paint effect has run; hiding the pages then has nothing to release and
       the width stays 300 (a CI flake on slow runners). */
    setPagesVisible(true);
    await waitFor(() => expect(pdfjs.render.mock.calls.length).toBeGreaterThanOrEqual(2));
    expect(canvas.width).toBeGreaterThan(0);
    expect(canvas.height).toBeGreaterThan(0);

    setPagesVisible(false);
    await waitFor(() => expect(canvas.width).toBe(0), { timeout: 4000 });
    expect(canvas.height).toBe(0);

    // The box it occupies is untouched, so nothing above or below it moves.
    expect(canvas.style.width).toBe(reservedWidth);

    // And coming back to it paints it again.
    const paintsBefore = pdfjs.render.mock.calls.length;
    setPagesVisible(true);
    await waitFor(() => expect(pdfjs.render.mock.calls.length).toBeGreaterThan(paintsBefore));
    expect(canvas.width).toBeGreaterThan(0);
  });
});
