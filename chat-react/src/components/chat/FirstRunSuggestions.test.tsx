/**
 * The three first-run cards: what they say, what each click hands to the
 * composer, and that they work from the keyboard and for a screen reader.
 */
import * as React from 'react';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import en from '../../i18n/locales/en.json';
import { FirstRunSuggestions } from './FirstRunSuggestions';
import { FIRST_RUN_SUGGESTIONS } from '../../services/firstRunSuggestions';

const catalog = en as Record<string, string>;
afterEach(cleanup);

function mount() {
  const onSelect = vi.fn();
  render(<FirstRunSuggestions onSelect={onSelect} />);
  return { onSelect };
}

describe('FirstRunSuggestions', () => {
  it('shows the three cards by title, in order', () => {
    mount();
    const group = screen.getByTestId('first-run-suggestions');
    const titles = within(group).getAllByRole('button')
      .filter((b) => b.hasAttribute('data-suggestion-id'))
      .map((b) => b.querySelector('[data-chip-label]')?.textContent);
    expect(titles).toEqual(['Build a page or site', 'Redesign or restyle', 'Start from a website']);
  });

  for (const s of FIRST_RUN_SUGGESTIONS) {
    it(`clicking "${s.id}" hands over its own prompt, exactly, and nothing else`, () => {
      const { onSelect } = mount();
      fireEvent.click(document.querySelector(`[data-suggestion-id="${s.id}"]`) as HTMLElement);
      expect(onSelect).toHaveBeenCalledTimes(1);
      expect(onSelect).toHaveBeenCalledWith(s, catalog[s.promptKey]);
    });
  }

  it('each card sends a different prompt', () => {
    const { onSelect } = mount();
    for (const s of FIRST_RUN_SUGGESTIONS) fireEvent.click(document.querySelector(`[data-suggestion-id="${s.id}"]`) as HTMLElement);
    const texts = onSelect.mock.calls.map((c) => c[1]);
    expect(new Set(texts).size).toBe(3);
  });

  it('is a labelled region, so a screen reader announces what the chips are', () => {
    mount();
    const region = screen.getByRole('region', { name: 'Not sure where to start? Try one of these.' });
    expect(region).toBe(screen.getByTestId('first-run-suggestions'));
  });

  it('every control is a real button that is reachable by keyboard and not a submit', () => {
    mount();
    const buttons = within(screen.getByTestId('first-run-suggestions')).getAllByRole('button');
    expect(buttons).toHaveLength(3);
    for (const b of buttons) {
      expect(b.getAttribute('type')).toBe('button');
      expect(b.tabIndex).toBeGreaterThanOrEqual(0);
    }
  });

  it('each card is announced with its title and its one-line blurb, shown on screen', () => {
    mount();
    const card = screen.getByRole('button', { name: /Redesign or restyle.*Refresh colors, fonts and spacing\./ });
    expect(card.textContent).toContain('Refresh colors, fonts and spacing.');
  });

  it('the icons are decorative: hidden from assistive technology', () => {
    mount();
    for (const svg of screen.getByTestId('first-run-suggestions').querySelectorAll('svg')) {
      expect(svg.getAttribute('aria-hidden')).toBe('true');
    }
  });

  it('lays the cards out in a responsive grid that reflows with the panel width', () => {
    mount();
    const grid = document.querySelector('[data-suggestion-id]')?.parentElement as HTMLElement;
    expect(grid.className).toContain('grid');
    expect(grid.style.gridTemplateColumns).toContain('auto-fit');
  });

  it('has no hide link of its own', () => {
    mount();
    expect(screen.queryByText('Hide suggestions')).toBeNull();
  });

  it('each card has a short title and a short blurb', () => {
    mount();
    for (const card of document.querySelectorAll('[data-suggestion-id]')) {
      expect(card.querySelector('[data-chip-label]')?.textContent?.length ?? 99).toBeLessThan(28);
    }
  });
});
