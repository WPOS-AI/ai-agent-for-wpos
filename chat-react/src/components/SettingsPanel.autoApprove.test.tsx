/**
 * Settings → Preferences → Auto-approve actions: the switch bound to the same
 * flag "Allow all" turns on, so a user can turn auto-approve back off. It is a
 * separate switch from Auto plan.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { SettingsSnapshot } from '../types/settings';

const settingsState = vi.hoisted(() => ({
  data: null as Partial<SettingsSnapshot> | null,
  update: vi.fn(),
}));
const chat = vi.hoisted(() => ({
  autoAllowTools: false,
  setAutoAllowTools: vi.fn(),
  autoPlan: false,
  setAutoPlan: vi.fn(),
}));

vi.mock('../hooks/useSettings', () => ({ useSettings: () => settingsState }));
vi.mock('../hooks/useTheme', () => ({ useTheme: () => ({ preference: 'system', setPreference: vi.fn() }) }));
vi.mock('../context/ChatContext', () => ({
  useChat: () => ({
    defaultModel: 'sonnet', setDefaultModel: vi.fn(), defaultModelReady: true,
    ...chat,
    clearContext: vi.fn(), compactConversation: vi.fn(),
    isCompacting: false, pushNotification: vi.fn(),
  }),
  DEMO_MODE: false,
}));

import { PreferencesContent } from './SettingsPanel';

const renderPrefs = () => render(<PreferencesContent totalTokens={0} contextWindowSize={200000} contextPct={0} />);
const sw = () => screen.getByRole('switch', { name: 'Auto-approve actions' });

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
  localStorage.clear();
  settingsState.data = { analytics_enabled: true, preferred_editor: 'gutenberg', wp_text_direction: 'ltr' };
  chat.autoAllowTools = false;
  chat.autoPlan = false;
  chat.setAutoAllowTools.mockReset();
  chat.setAutoPlan.mockReset();
});
afterEach(cleanup);

describe('Auto-approve actions switch', () => {
  it('is in Preferences with a title and an explanation that gated actions still ask', () => {
    renderPrefs();
    expect(sw()).toBeInTheDocument();
    expect(screen.getByText(/Payments and irreversible actions ask unless/)).toBeInTheDocument();
  });

  it('shows OFF when auto-approve is off', () => {
    renderPrefs();
    expect(sw()).toHaveAttribute('aria-checked', 'false');
  });

  it('shows ON after Allow all, and switching it OFF turns auto-approve off', () => {
    chat.autoAllowTools = true;
    renderPrefs();
    expect(sw()).toHaveAttribute('aria-checked', 'true');
    fireEvent.click(sw());
    expect(chat.setAutoAllowTools).toHaveBeenCalledWith(false);
    expect(chat.setAutoPlan).not.toHaveBeenCalled();
  });

  it('is a separate switch from Auto plan', () => {
    chat.autoAllowTools = true;
    renderPrefs();
    expect(screen.getByRole('switch', { name: 'Auto plan' })).toHaveAttribute('aria-checked', 'false');
  });
});
