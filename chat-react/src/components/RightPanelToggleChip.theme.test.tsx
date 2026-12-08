/**
 * Command Center's quick light / dark flip, beside the panel toggle. It goes through the same preference as Settings (useTheme), which
 * saves the pick on the account so Workspace and Creators follow it. It says what a click does, and the chip carries it in both places.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const layout = vi.hoisted(() => ({ rightPanelCollapsed: true, toggleRightPanelCollapsed: () => {} }));
vi.mock('../context/LayoutContext', () => ({ useLayout: () => layout }));
vi.mock('../context/ChatContext', () => ({ useChat: () => ({ credits: null }) }));
const themeState = vi.hoisted(() => ({ theme: 'dark' as 'dark' | 'light', setPreference: vi.fn() }));
vi.mock('../hooks/useTheme', () => ({ useTheme: () => ({ theme: themeState.theme, preference: themeState.theme, setPreference: themeState.setPreference, setTheme: themeState.setPreference }) }));

import { RightPanelToggleChip, ThemeToggleButton } from './RightPanelToggleChip';

afterEach(() => { cleanup(); themeState.setPreference.mockReset(); });

describe('the Command Center theme flip', () => {
  it('dark: offers light, and a click picks light', () => {
    themeState.theme = 'dark';
    render(<ThemeToggleButton />);
    const btn = screen.getByRole('button', { name: 'Switch to light mode' });
    fireEvent.click(btn);
    expect(themeState.setPreference).toHaveBeenCalledExactlyOnceWith('light');
  });

  it('light: offers dark, and a click picks dark', () => {
    themeState.theme = 'light';
    render(<ThemeToggleButton />);
    fireEvent.click(screen.getByRole('button', { name: 'Switch to dark mode' }));
    expect(themeState.setPreference).toHaveBeenCalledExactlyOnceWith('dark');
  });

  it('is a chip beside the panel toggle, in the same place the credits and the panel toggle are', () => {
    themeState.theme = 'dark';
    render(<RightPanelToggleChip />);
    const flip = screen.getByTestId('theme-toggle');
    const panel = screen.getByRole('button', { name: 'Show right panel' });
    expect(flip.nextElementSibling).toBe(panel);
    expect(flip).toHaveClass('ewb-panel-toggle');
  });
});
