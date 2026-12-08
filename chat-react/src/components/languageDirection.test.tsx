/**
 * Settings → Language: switches the plugin's layout direction without
 * touching the WordPress language. Pins that
 *  - the default is Auto (an untouched install keeps following WordPress),
 *  - picking RTL / LTR flips the app at once (mount point + portal root) and
 *    saves the per-user preference,
 *  - Auto goes back to WordPress's direction,
 *  - a failed save puts the previous direction back.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { SettingsSnapshot } from '../types/settings';

const settingsState = vi.hoisted(() => ({
  data: null as Partial<SettingsSnapshot> | null,
  update: vi.fn(),
}));

vi.mock('../hooks/useSettings', () => ({
  useSettings: () => settingsState,
}));
vi.mock('../hooks/useTheme', () => ({
  useTheme: () => ({ preference: 'system', setPreference: vi.fn() }),
}));
vi.mock('../context/ChatContext', () => ({
  useChat: () => ({
    defaultModel: 'sonnet',
    setDefaultModel: vi.fn(),
    defaultModelReady: true,
    autoPlan: false,
    setAutoPlan: vi.fn(),
    autoAllowTools: false,
    setAutoAllowTools: vi.fn(),
    clearContext: vi.fn(),
    compactConversation: vi.fn(),
    isCompacting: false,
    pushNotification: vi.fn(),
  }),
  DEMO_MODE: false,
}));

import { PreferencesContent } from './SettingsPanel';
import { PORTAL_ROOT_ID, portalRoot } from '../utils/direction';

const root = () => document.getElementById('wpos-chat-root')!;
const group = () => screen.getByRole('group', { name: 'Layout direction' });
const option = (label: string) => {
  const btn = Array.from(group().querySelectorAll('[role="button"]')).find((b) => b.textContent === label);
  if (!btn) throw new Error(`no ${label} option`);
  return btn as HTMLElement;
};
const renderPrefs = () => render(<PreferencesContent totalTokens={0} contextWindowSize={200000} contextPct={0} />, { container: root() });

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
  settingsState.data = { analytics_enabled: true, preferred_editor: 'gutenberg', wp_text_direction: 'ltr' };
  settingsState.update.mockReset().mockResolvedValue({});
});

afterEach(() => {
  cleanup();
  document.body.innerHTML = '';
});

describe('Settings → Language', () => {
  it('defaults to Auto, so an untouched install keeps following WordPress', () => {
    renderPrefs();
    expect(option('Auto')).toHaveAttribute('aria-pressed', 'true');
    expect(root()).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText('Auto follows the selected language (LTR).')).toBeInTheDocument();
  });

  it('RTL flips the app and its portals at once and saves the preference', async () => {
    portalRoot(); // a modal or toast already mounted
    renderPrefs();
    await act(async () => { fireEvent.click(option('RTL')); });
    expect(root()).toHaveAttribute('dir', 'rtl');
    expect(document.getElementById(PORTAL_ROOT_ID)).toHaveAttribute('dir', 'rtl');
    expect(settingsState.update).toHaveBeenCalledWith({ text_direction: 'rtl' });
  });

  it('LTR forces left-to-right inside an RTL WordPress admin', async () => {
    root().setAttribute('dir', 'rtl');
    settingsState.data = { ...settingsState.data, wp_text_direction: 'rtl' };
    renderPrefs();
    await act(async () => { fireEvent.click(option('LTR')); });
    expect(root()).toHaveAttribute('dir', 'ltr');
    expect(settingsState.update).toHaveBeenCalledWith({ text_direction: 'ltr' });
  });

  it('Auto goes back to the WordPress direction', async () => {
    root().setAttribute('dir', 'ltr');
    settingsState.data = { ...settingsState.data, text_direction: 'ltr', wp_text_direction: 'rtl' };
    renderPrefs();
    expect(option('LTR')).toHaveAttribute('aria-pressed', 'true');
    await act(async () => { fireEvent.click(option('Auto')); });
    expect(root()).toHaveAttribute('dir', 'rtl');
    expect(settingsState.update).toHaveBeenCalledWith({ text_direction: 'auto' });
  });

  it('puts the previous direction back when the save fails', async () => {
    settingsState.update.mockRejectedValue(new Error('offline'));
    renderPrefs();
    await act(async () => { fireEvent.click(option('RTL')); });
    expect(root()).toHaveAttribute('dir', 'ltr');
  });

  it('saves even before the settings snapshot has loaded, starting from the saved choice', async () => {
    // The page config carries the saved preference before GET /settings returns.
    (window as { wposConfig?: unknown }).wposConfig = { uiLanguagePreference: 'fr', wpLocale: 'en_US' };
    settingsState.data = null;
    renderPrefs();
    expect(screen.getByRole('button', { name: 'Language' })).toHaveTextContent('Français');
    await act(async () => { fireEvent.click(option('RTL')); });
    expect(root()).toHaveAttribute('dir', 'rtl');
    expect(settingsState.update).toHaveBeenCalledWith({ text_direction: 'rtl' });
    delete (window as { wposConfig?: unknown }).wposConfig;
  });
});
