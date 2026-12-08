/**
 * Welcome screen with the first-run cards: they sit in the COMPOSER'S column.
 *
 * The composer box is inset by its own inline padding (ChatInput welcomeMode)
 * inside the same 790 wrapper. The cards were once placed in the bare wrapper,
 * which made them 20px wider than the composer on each side. This pins the
 * wrapper recipe so the label, the first card and the hide button start and end
 * where the composer box does.
 */
import * as React from 'react';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { WelcomeScreen } from './WelcomeScreen';
// `?raw` rather than node:fs: the app's tsconfig carries Vite's types, not Node's
// (same as attachmentBadge.theme.test.ts).
import composerSource from './ChatInput.tsx?raw';

afterEach(cleanup);

const suggestions = (show: boolean) => ({ show, onSelect: vi.fn() });

describe('WelcomeScreen first-run cards', () => {
  it('shows the composer slot and the heading with or without the cards', () => {
    render(<WelcomeScreen suggestions={suggestions(false)}><textarea aria-label="composer" /></WelcomeScreen>);
    expect(screen.getByLabelText('composer')).toBeTruthy();
    expect(screen.getByRole('heading', { level: 1 })).toBeTruthy();
    expect(screen.queryByTestId('first-run-suggestions')).toBeNull();
  });

  it('renders the cards only when told to', () => {
    render(<WelcomeScreen suggestions={suggestions(true)}><textarea aria-label="composer" /></WelcomeScreen>);
    expect(screen.getByTestId('first-run-suggestions')).toBeTruthy();
    expect(document.querySelectorAll('[data-suggestion-id]')).toHaveLength(3);
  });

  it('renders nothing extra when no suggestions are given', () => {
    render(<WelcomeScreen><textarea aria-label="composer" /></WelcomeScreen>);
    expect(screen.queryByTestId('first-run-suggestions')).toBeNull();
  });

  it('with the cards showing, the composer is pinned below the centred heading and cards', () => {
    render(<WelcomeScreen suggestions={suggestions(true)}><textarea aria-label="composer" /></WelcomeScreen>);
    const pinned = screen.getByTestId('welcome-pinned');
    const bottom = screen.getByTestId('welcome-composer-bottom');
    const middle = screen.getByRole('heading', { level: 1 }).parentElement as HTMLElement;
    expect(pinned.className).toContain('h-full');
    expect(middle.className).toContain('my-auto');
    expect(middle.parentElement?.className).toContain('overflow-y-auto');
    expect(middle.contains(screen.getByTestId('first-run-suggestions'))).toBe(true);
    expect(pinned.lastElementChild).toBe(bottom);
    expect(bottom.contains(screen.getByLabelText('composer'))).toBe(true);
    expect(bottom.querySelector('[data-testid="chat-disclaimer"]')).toBeTruthy();
  });

  it('without the cards the layout is not pinned', () => {
    render(<WelcomeScreen suggestions={suggestions(false)}><textarea aria-label="composer" /></WelcomeScreen>);
    expect(screen.queryByTestId('welcome-pinned')).toBeNull();
  });

  it("puts the cards in the composer's column: its inline padding, then its content max", () => {
    render(<WelcomeScreen suggestions={suggestions(true)} />);
    const section = screen.getByTestId('first-run-suggestions');
    const column = section.parentElement as HTMLElement;          // centred, content-max wide
    const wrapper = column.parentElement as HTMLElement;          // 790 wrapper with the composer's padding

    expect(column.getAttribute('style')).toContain('max-width: var(--chat-content-max)');
    const wrapperStyle = wrapper.getAttribute('style') ?? '';
    expect(wrapperStyle).toContain('max-width: 790px');
    expect(wrapperStyle).toContain('padding-inline-start: var(--chat-pad-x, 20px)');
    expect(wrapperStyle).toContain('padding-inline-end: var(--chat-pad-x, 20px)');
    expect(wrapperStyle).toContain('box-sizing: border-box');
  });

  it('uses the same padding variable and fallback as the composer, so they cannot drift apart', () => {
    expect(composerSource).toContain("paddingInlineStart: 'var(--chat-pad-x, 20px)'");
    expect(composerSource).toContain("paddingInlineEnd: 'var(--chat-pad-x, 20px)'");
  });
});
