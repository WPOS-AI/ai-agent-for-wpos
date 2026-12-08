import { describe, it, expect } from 'vitest';
import { fitLayoutWidth, documentClipsX, MAX_PREVIEW_LAYOUT_W } from './previewFit';

describe('fitLayoutWidth — desktop preview never cuts a wide page off', () => {
  it('keeps the 1280 viewport when the page fits', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1280, scrollW: 1280, clientW: 1280, clipsX: false })).toBe(1280);
  });

  it('ignores 1px sub-pixel overflow', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1280, scrollW: 1281, clientW: 1280, clipsX: false })).toBe(1280);
  });

  it('widens to a fixed 1440 canvas so the whole page scales into the panel', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1280, scrollW: 1440, clientW: 1280, clipsX: false })).toBe(1440);
  });

  it('adds the remaining overflow on top of an already widened layout', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1440, scrollW: 1500, clientW: 1440, clipsX: false })).toBe(1500);
  });

  it('leaves a page that clips its own x-overflow as the browser would show it', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1280, scrollW: 1700, clientW: 1280, clipsX: true })).toBe(1280);
  });

  it('caps runaway widths', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1280, scrollW: 9000, clientW: 1280, clipsX: false })).toBe(MAX_PREVIEW_LAYOUT_W);
  });

  it('never shrinks below the base viewport or current width, and tolerates unmeasured docs', () => {
    expect(fitLayoutWidth({ baseW: 1280, currentW: 0, scrollW: 0, clientW: 0, clipsX: false })).toBe(1280);
    expect(fitLayoutWidth({ baseW: 1280, currentW: 1440, scrollW: 1440, clientW: 1440, clipsX: false })).toBe(1440);
  });
});

describe('documentClipsX', () => {
  it('detects overflow-x hidden on html or body', () => {
    const doc = document.implementation.createHTMLDocument('t');
    // jsdom documents from createHTMLDocument have no defaultView → treated as not clipping
    expect(documentClipsX(doc)).toBe(false);

    document.body.style.overflowX = 'hidden';
    expect(documentClipsX(document)).toBe(true);
    document.body.style.overflowX = '';
    document.documentElement.style.overflowX = 'clip';
    expect(documentClipsX(document)).toBe(true);
    document.documentElement.style.overflowX = '';
    expect(documentClipsX(document)).toBe(false);
  });
});
