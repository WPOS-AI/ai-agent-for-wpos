/**
 * Settings → Preferences → Starter suggestions: the switch that decides whether
 * the first-run cards show.
 *
 *   everyone reads ON by default (cards are visible for all users)
 *   switching OFF hides them, and the choice is remembered
 *   it is the only on/off control (the welcome screen has no links)
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { SettingsSnapshot } from '../types/settings';

const settingsState = vi.hoisted(() => ({
  data: null as Partial<SettingsSnapshot> | null,
  update: vi.fn(),
}));
const track = vi.hoisted(() => ({ calls: [] as Array<unknown[]> }));

vi.mock('../hooks/useSettings', () => ({ useSettings: () => settingsState }));
vi.mock('../hooks/useTheme', () => ({ useTheme: () => ({ preference: 'system', setPreference: vi.fn() }) }));
vi.mock('../context/ChatContext', () => ({
  useChat: () => ({
    defaultModel: 'sonnet', setDefaultModel: vi.fn(), defaultModelReady: true,
    autoPlan: false, setAutoPlan: vi.fn(), autoAllowTools: false, setAutoAllowTools: vi.fn(),
    clearContext: vi.fn(), compactConversation: vi.fn(),
    isCompacting: false, pushNotification: vi.fn(),
  }),
  DEMO_MODE: false,
}));
vi.mock('../utils/analytics', () => ({
  analytics: {
    firstRunSuggestionsToggled: (...a: unknown[]) => track.calls.push(['toggled', ...a]),
    firstRunSuggestionsShown: () => {},
    firstRunSuggestionClicked: () => {},
  },
}));

import { PreferencesContent } from './SettingsPanel';
import {
  FIRST_RUN_MODE_KEY,
  getFirstRunMode,
  resetFirstRunModeForTests,
  setFirstRunMode,
} from '../services/firstRunSuggestions';

const renderPrefs = () => render(<PreferencesContent totalTokens={0} contextWindowSize={200000} contextPct={0} />);
const sw = () => screen.getByRole('switch', { name: 'Starter suggestions' });

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
  localStorage.clear();
  resetFirstRunModeForTests();
  track.calls.length = 0;
  settingsState.data = { analytics_enabled: true, preferred_editor: 'gutenberg', wp_text_direction: 'ltr' };
  settingsState.update.mockReset().mockResolvedValue({});
});
afterEach(cleanup);

describe('Starter suggestions switch', () => {
  it('is in Preferences with a title and an explanation', () => {
    renderPrefs();
    expect(sw()).toBeInTheDocument();
    expect(screen.getByText('Starter suggestions')).toBeInTheDocument();
    expect(screen.getByText(/Show starter ideas on the New task screen/)).toBeInTheDocument();
  });

  it('reads ON by default for everyone', () => {
    renderPrefs();
    expect(sw()).toHaveAttribute('aria-checked', 'true');
  });

  it('switching OFF hides the cards, and switching ON restores them', () => {
    const view = renderPrefs();
    fireEvent.click(sw());
    expect(getFirstRunMode()).toBe('off');
    fireEvent.click(sw());
    expect(getFirstRunMode()).toBe('on');
    expect(localStorage.getItem(FIRST_RUN_MODE_KEY)).toBe('on');
    view.rerender(<PreferencesContent totalTokens={0} contextWindowSize={200000} contextPct={0} />);
    expect(sw()).toHaveAttribute('aria-checked', 'true');
  });

  it('switching OFF is remembered', () => {
    renderPrefs();
    fireEvent.click(sw());
    expect(getFirstRunMode()).toBe('off');
    expect(localStorage.getItem(FIRST_RUN_MODE_KEY)).toBe('off');
    expect(sw()).toHaveAttribute('aria-checked', 'false');
  });

  it('works from the keyboard', () => {
    renderPrefs();
    fireEvent.keyDown(sw(), { key: 'Enter' });
    expect(getFirstRunMode()).toBe('off');
  });

  it('follows a change made elsewhere (another tab or surface) at once', () => {
    renderPrefs();
    expect(sw()).toHaveAttribute('aria-checked', 'true');
    act(() => { setFirstRunMode('off'); });
    expect(sw()).toHaveAttribute('aria-checked', 'false');
  });

  it('reports the change with its source, and nothing else', () => {
    renderPrefs();
    fireEvent.click(sw());
    expect(track.calls).toEqual([['toggled', false, 'settings']]);
  });
});
