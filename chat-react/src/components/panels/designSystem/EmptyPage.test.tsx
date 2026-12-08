/**
 * A Design System page with nothing to show ("Not available from the live
 * site") is centred in the space below its header, not left hugging the top.
 *
 * jsdom does no layout, so this pins the structure that produces the centring:
 * a column as tall as the page area, the header at its top, and the empty state
 * growing into the rest and centring its content. And that ONLY the empty
 * branches changed, so a populated page's markup and spacing are untouched.
 */
import * as React from 'react';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { EmptyPage, EmptyState } from './shared';
import viewSource from './DesignSystemView.tsx?raw';
import logoSource from './LogoPage.tsx?raw';
import colorsSource from './ColorsPage.tsx?raw';
import typographySource from './TypographyPage.tsx?raw';
import uiSource from './UiElementsPage.tsx?raw';
import spacingSource from './SpacingIconsPage.tsx?raw';
import overviewSource from './OverviewPage.tsx?raw';
import moodboardSource from '../MoodboardPanel.tsx?raw';

afterEach(cleanup);

describe('EmptyPage', () => {
  const props = { title: 'Not available from the live site', hint: 'WordPress has no Site Logo.', action: { label: 'Ask the agent to add one', onClick: vi.fn() } };

  it('is a column as tall as the page area, with the header first', () => {
    const { container } = render(<EmptyPage header={<header>Logo</header>} {...props} />);
    const column = container.firstElementChild as HTMLElement;
    expect(column.className).toContain('flex');
    expect(column.className).toContain('flex-col');
    expect(column.className).toContain('min-h-full');
    expect(column.firstElementChild?.tagName).toBe('HEADER');
  });

  it('centres the message in the space left below the header, both ways', () => {
    render(<EmptyPage header={<header>Logo</header>} {...props} />);
    const state = screen.getByRole('status');
    expect(state.className).toContain('flex-1');
    expect(state.className).toContain('justify-center');
    expect(state.className).toContain('items-center');
    expect(state.className).toContain('text-center');
    // It grows into the space; it does not pad itself down from the top.
    expect(state.className).not.toContain('py-10');
  });

  it('keeps a minimum height, so a short panel still shows it whole', () => {
    render(<EmptyPage header={<header>Logo</header>} {...props} />);
    expect(screen.getByRole('status').className).toContain('min-h-[240px]');
  });

  it('shows the title, the hint and the action', () => {
    render(<EmptyPage header={<header>Logo</header>} {...props} />);
    expect(screen.getByText('Not available from the live site')).toBeTruthy();
    expect(screen.getByText('WordPress has no Site Logo.')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Ask the agent to add one' })).toBeTruthy();
  });

  it('the plain EmptyState and the whole-panel fill variant are unchanged', () => {
    const { container, rerender } = render(<EmptyState title="x" />);
    expect((container.firstElementChild as HTMLElement).className).toContain('py-10');
    rerender(<EmptyState title="x" fill />);
    expect((container.firstElementChild as HTMLElement).className).toContain('h-full');
    expect((container.firstElementChild as HTMLElement).className).not.toContain('flex-1');
  });
});

describe('every page uses it for its empty state, and only there', () => {
  const pages: Record<string, string> = {
    Logo: logoSource, Colors: colorsSource, Typography: typographySource, 'UI elements': uiSource, 'Spacing & icons': spacingSource, Overview: overviewSource, Moodboard: moodboardSource,
  };

  for (const [name, source] of Object.entries(pages)) {
    it(`${name}: the empty branch is an EmptyPage and no bare header-plus-EmptyState is left`, () => {
      expect(source).toMatch(/<EmptyPage header=/);
      expect(source).not.toMatch(/<EmptyState/);
      expect(source).not.toMatch(/<>\s*\{header\}\s*<Empty/);
    });
  }

  it('the page area grows, so the empty page has a height to fill', () => {
    expect(viewSource).toContain('<main className="flex-1 min-h-0 overflow-y-auto px-5 pb-4 flex flex-col">');
    expect(viewSource).toMatch(/<main[^>]*>\s*<div className="flex-1">/);
  });

  it('the whole-panel states ("no live data") keep the fill variant', () => {
    expect(viewSource).toMatch(/<EmptyState fill /);
  });
});
