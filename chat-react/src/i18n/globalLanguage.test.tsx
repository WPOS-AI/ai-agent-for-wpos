/**
 * Settings → Language is global. Regression for the bug where switching to
 * Urdu or French translated the right panel but left the LEFT sidebar in
 * English: every surface reads the same catalog through useT(), so one
 * switch re-renders both sides, and the direction applies to the whole app.
 *
 * Rendered here: the left sidebar (ConversationsPanel) and the right-panel
 * toggle (PanelToggleButton), side by side under one app root.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, render, screen } from '@testing-library/react';

const chat = {
  conversations: [{ id: 'c1', title: 'New Chat', created_at: '', updated_at: '' }],
  currentConversation: null,
  isLoadingConversations: false,
  hasMoreConversations: false,
  deleteConversation: vi.fn(),
  startNewChat: vi.fn(),
  loadMoreConversations: vi.fn(),
  updateConversation: vi.fn(),
  toggleFavorite: vi.fn(),
  usage: null,
  credits: null,
  selectConversation: vi.fn(() => Promise.resolve()),
};
const layout = vi.hoisted(() => ({ conversationsOpen: true, rightPanelCollapsed: true, toggleRightPanelCollapsed: () => {} }));

vi.mock('../context/ChatContext', () => ({ useChat: () => chat, DEMO_MODE: false }));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => new Proxy(layout, {
    get: (t, p) => (p in t ? (t as Record<string | symbol, unknown>)[p] : () => undefined),
  }),
}));

import { ConversationsPanel } from '../components/ConversationsPanel';
import { PanelToggleButton } from '../components/RightPanelToggleChip';
import { resetI18nForTests, setLanguage, translate } from './index';
import { effectiveDirection, languageDirection } from './languages';
import { applyAppDirection, getDirection } from '../utils/direction';

const root = () => document.getElementById('wpos-chat-root')!;

function renderBothSides() {
  return render(
    <>
      <ConversationsPanel />
      <PanelToggleButton onToggle={() => {}} expanded={false} />
    </>,
    { container: root() },
  );
}

/** What Settings → Language does: load the catalog and set the direction. */
async function switchTo(code: string) {
  await act(async () => {
    await setLanguage(code);
    applyAppDirection(effectiveDirection('auto', code, 'ltr'));
  });
}

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
});
afterEach(() => {
  cleanup();
  act(() => resetI18nForTests());
  document.body.innerHTML = '';
});

describe('one language switch reaches every side of the plugin', () => {
  it('English is the default on both sides', () => {
    renderBothSides();
    expect(screen.getByText('New task')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Show right panel' })).toBeInTheDocument();
    expect(getDirection(root())).toBe('ltr');
  });

  for (const code of ['ur', 'fr', 'ar', 'he', 'fa', 'hi'] as const) {
    it(`${code}: the left sidebar and the right panel both translate, laid out ${languageDirection(code)}`, async () => {
      renderBothSides();
      await switchTo(code);

      const newTask = translate(code, 'shell.sidebar.newTask');
      const showPanel = translate(code, 'shell.panelToggle.showRightPanel');
      // The catalog really has these strings in this language…
      expect(newTask).not.toBe('New task');
      expect(showPanel).not.toBe('Show right panel');
      // …and both sides show them after ONE switch.
      expect(screen.getByText(newTask)).toBeInTheDocument();
      expect(screen.getByRole('button', { name: showPanel })).toBeInTheDocument();
      expect(screen.queryByText('New task')).toBeNull();
      expect(getDirection(root())).toBe(languageDirection(code));
      expect(root()).toHaveAttribute('lang', code);
    });
  }

  it('switching back to English restores both sides and LTR', async () => {
    renderBothSides();
    await switchTo('ur');
    await switchTo('en');
    expect(screen.getByText('New task')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Show right panel' })).toBeInTheDocument();
    expect(getDirection(root())).toBe('ltr');
  });

  it('a language with no catalog still switches direction and falls back to English text', async () => {
    renderBothSides();
    await switchTo('ps'); // Pashto: offered, RTL, no catalog shipped
    expect(screen.getByText('New task')).toBeInTheDocument();
    expect(getDirection(root())).toBe('rtl');
  });
});
