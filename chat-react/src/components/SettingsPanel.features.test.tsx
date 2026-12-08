/**
 * Settings → Preferences: the Native Elementor widgets section is full-edition
 * only (`features.atomic_widgets`). A missing features map or key means the
 * full edition, so it shows; `false` (the free edition) hides it.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render, screen } from '@testing-library/react';
import type { SettingsSnapshot } from '../types/settings';

const settingsState = vi.hoisted(() => ({
  data: null as Partial<SettingsSnapshot> | null,
  update: vi.fn(),
}));
const widgetApi = vi.hoisted(() => ({
  getNativeWidgets: vi.fn(() => Promise.resolve({ enabled: false, elementor_ready: true, can_change: true, message: null })),
  setNativeWidgets: vi.fn(),
}));

vi.mock('../hooks/useSettings', () => ({ useSettings: () => settingsState }));
vi.mock('../hooks/useTheme', () => ({ useTheme: () => ({ preference: 'system', setPreference: vi.fn() }) }));
vi.mock('../services/settingsApi', async (orig) => {
  const real = await orig<typeof import('../services/settingsApi')>();
  return { ...real, settingsApi: { ...real.settingsApi, widgetBuilder: widgetApi } };
});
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
const nativeSwitch = () => screen.queryByRole('switch', { name: 'Native Elementor widgets' });

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
  widgetApi.getNativeWidgets.mockClear();
  settingsState.data = { analytics_enabled: false, preferred_editor: 'gutenberg', wp_text_direction: 'ltr' };
});
afterEach(() => {
  cleanup();
  delete (window as any).wposConfig;
});

describe('NativeWidgetsSection features.atomic_widgets gating', () => {
  it('shows with no features map (full edition)', () => {
    (window as any).wposConfig = {};
    renderPrefs();
    expect(nativeSwitch()).toBeInTheDocument();
  });

  it('shows when atomic_widgets is unset or true', () => {
    (window as any).wposConfig = { features: { file_editor: false } };
    renderPrefs();
    expect(nativeSwitch()).toBeInTheDocument();
    cleanup();
    (window as any).wposConfig = { features: { atomic_widgets: true } };
    renderPrefs();
    expect(nativeSwitch()).toBeInTheDocument();
  });

  it('is hidden in the free edition (atomic_widgets false)', () => {
    (window as any).wposConfig = { features: { atomic_widgets: false } };
    renderPrefs();
    expect(nativeSwitch()).toBeNull();
    expect(widgetApi.getNativeWidgets).not.toHaveBeenCalled();
  });
});
