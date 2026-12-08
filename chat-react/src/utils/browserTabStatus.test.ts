import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clearBrowserTabStatus, showBrowserTabStatus } from './browserTabStatus';

let hidden = true;
beforeEach(() => {
  hidden = true;
  vi.spyOn(document, 'hidden', 'get').mockImplementation(() => hidden);
  vi.useFakeTimers();
  document.head.innerHTML = '<link rel="icon" href="/site.png" type="image/png" sizes="32x32">';
  document.title = 'WPOS Sandbox';
});
afterEach(() => {
  clearBrowserTabStatus();
  vi.restoreAllMocks();
  vi.useRealTimers();
  document.head.innerHTML = '';
});

const icon = () => document.querySelector<HTMLLinkElement>('link[rel="icon"]')!;
const svg = () => decodeURIComponent(icon().href);

describe('browser tab status', () => {
  it('keeps the normal favicon and title while viewing the tab for every status', () => {
    hidden = false;
    for (const status of ['done', 'question', 'error'] as const) {
      showBrowserTabStatus(status);
      expect(document.title).toBe('WPOS Sandbox');
      expect(icon().getAttribute('href')).toBe('/site.png');
    }
    expect(vi.getTimerCount()).toBe(0);
    hidden = true;
    document.dispatchEvent(new Event('visibilitychange'));
    expect(icon().getAttribute('href')).toBe('/site.png');
  });

  it('shows completion, question and error icons, with errors surviving a trailing result', () => {
    showBrowserTabStatus('done');
    expect(document.title).toBe('Done! WPOS');
    expect(svg()).toContain('#16c05a');
    expect(svg()).toContain('M4.5 17l8 8'); // tick
    showBrowserTabStatus('question');
    expect(svg()).toContain('#ffffff'); // white hand
    showBrowserTabStatus('error');
    expect(document.title).toBe('Error · WPOS');
    expect(svg()).toContain('#ef4444');
    expect(svg()).toContain('M16 4.5v16'); // exclamation mark
    showBrowserTabStatus('done');
    expect(document.title).toBe('Error · WPOS');
    expect(svg()).toContain('#ef4444');
  });

  it('restores the original site icon and title when returning to the tab', () => {
    showBrowserTabStatus('done');
    showBrowserTabStatus('error');
    document.dispatchEvent(new Event('visibilitychange'));
    expect(svg()).toContain('#ef4444');
    hidden = false;
    document.dispatchEvent(new Event('visibilitychange'));
    expect(document.title).toBe('WPOS Sandbox');
    expect(icon().getAttribute('href')).toBe('/site.png');
    expect(icon().type).toBe('image/png');
    expect(icon().getAttribute('sizes')).toBe('32x32');
    expect(vi.getTimerCount()).toBe(0);
  });

  it('clears the indicator for a retry and restores after the fallback timeout', () => {
    showBrowserTabStatus('error');
    clearBrowserTabStatus();
    showBrowserTabStatus('done');
    expect(document.title).toBe('Done! WPOS');
    vi.advanceTimersByTime(60000);
    expect(document.title).toBe('WPOS Sandbox');
    expect(icon().getAttribute('href')).toBe('/site.png');
  });

  it('points a temporary icon back at the site default when the site had none', () => {
    document.head.innerHTML = '';
    showBrowserTabStatus('error');
    expect(icon()).not.toBeNull();
    clearBrowserTabStatus();
    expect(icon().getAttribute('href')).toBe(`${location.origin}/favicon.ico`);
  });
});
