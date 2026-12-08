/**
 * Settings → Preferences → Allow SVG uploads (PG-046): a site-wide switch,
 * off by default, saved through PATCH /settings. Hidden when the PHP snapshot
 * predates the setting.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { SettingsSnapshot } from '../types/settings';

const settingsState = vi.hoisted(() => ({
  data: null as Partial<SettingsSnapshot> | null,
  update: vi.fn(),
}));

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

import { PreferencesContent } from './SettingsPanel';

const renderPrefs = () => render(<PreferencesContent totalTokens={0} contextWindowSize={200000} contextPct={0} />);
const sw = () => screen.queryByRole('switch', { name: 'Allow SVG uploads' });

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
  settingsState.data = { analytics_enabled: true, preferred_editor: 'gutenberg', wp_text_direction: 'ltr', svg_uploads_enabled: false };
  settingsState.update.mockReset().mockResolvedValue({});
});
afterEach(cleanup);

describe('Allow SVG uploads switch', () => {
  it('shows OFF with an explanation and saves ON', () => {
    renderPrefs();
    expect(sw()).toHaveAttribute('aria-checked', 'false');
    expect(screen.getByText(/Allow sanitized SVG uploads to the Media Library/)).toBeInTheDocument();
    fireEvent.click(sw()!);
    expect(settingsState.update).toHaveBeenCalledWith({ svg_uploads_enabled: true });
  });

  it('is hidden when the site does not report the setting', () => {
    delete settingsState.data!.svg_uploads_enabled;
    renderPrefs();
    expect(sw()).toBeNull();
  });
});
