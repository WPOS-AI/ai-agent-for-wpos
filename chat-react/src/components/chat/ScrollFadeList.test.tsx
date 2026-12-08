import { afterEach, describe, it, expect } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';
import { ScrollFadeList } from './ScrollFadeList';

/**
 * The scroll fades of the pickers above the composer: the design system's,
 * from the Files panel list. jsdom has no layout, so each case gives the list
 * a scroll geometry by hand and scrolls it.
 */
afterEach(cleanup);

function renderList() {
  render(<ScrollFadeList><div>row</div></ScrollFadeList>);
  return document.querySelector('.ewb-lib-scroll-y') as HTMLElement;
}

function scrollTo(list: HTMLElement, { scrollTop, scrollHeight, clientHeight }: Record<string, number>) {
  Object.defineProperty(list, 'scrollHeight', { configurable: true, value: scrollHeight });
  Object.defineProperty(list, 'clientHeight', { configurable: true, value: clientHeight });
  Object.defineProperty(list, 'scrollTop', { configurable: true, writable: true, value: scrollTop });
  fireEvent.scroll(list);
}

const fade = (edge: 'top' | 'bottom') => screen.queryByTestId(`scroll-fade-${edge}`);

describe('ScrollFadeList', () => {
  it('at rest with more below: only the bottom fade, so the first row is never dimmed', () => {
    scrollTo(renderList(), { scrollTop: 0, scrollHeight: 900, clientHeight: 320 });
    expect(fade('top')).toBeNull();
    expect(fade('bottom')).toBeTruthy();
  });

  it('scrolled part way: both fades', () => {
    scrollTo(renderList(), { scrollTop: 200, scrollHeight: 900, clientHeight: 320 });
    expect(fade('top')).toBeTruthy();
    expect(fade('bottom')).toBeTruthy();
  });

  it('at the bottom: only the top fade, so the last row is never dimmed', () => {
    scrollTo(renderList(), { scrollTop: 580, scrollHeight: 900, clientHeight: 320 });
    expect(fade('top')).toBeTruthy();
    expect(fade('bottom')).toBeNull();
  });

  it('a list that fits: no fades at all', () => {
    scrollTo(renderList(), { scrollTop: 0, scrollHeight: 300, clientHeight: 320 });
    expect(fade('top')).toBeNull();
    expect(fade('bottom')).toBeNull();
  });

  it('fades from the surface it sits on, and lets clicks through', () => {
    scrollTo(renderList(), { scrollTop: 200, scrollHeight: 900, clientHeight: 320 });
    for (const edge of ['top', 'bottom'] as const) {
      const el = fade(edge)!;
      expect(el.style.pointerEvents).toBe('none');
      expect(el.style.background).toContain('var(--surface-composer)');
    }
    expect(fade('top')!.style.height).toBe('24px');
    expect(fade('bottom')!.style.height).toBe('56px');
  });
});
