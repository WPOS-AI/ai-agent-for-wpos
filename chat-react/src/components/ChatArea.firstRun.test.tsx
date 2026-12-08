/**
 * First-run suggestions on the welcome screen: when they show, what a click
 * does to the composer, and when the view is reported.
 *
 *   blank New task screen   cards show, for everyone (no first-time detection)
 *   open conversation       no cards
 *   out of credits          no cards
 *   Settings switch off     no cards
 *   click a card            the prompt goes through chatInputBus.starter, never sent
 *   view event              one per time the cards render, never for an open chat
 */
import * as React from 'react';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import en from '../i18n/locales/en.json';

type Chat = Record<string, unknown>;
const chat = vi.hoisted(() => ({ value: {} as Chat }));
vi.mock('../context/ChatContext', () => ({ useChat: () => chat.value }));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => ({ previewMode: 'none', browserExpanded: false, setBrowserExpanded: () => {} }),
}));
// The heavy neighbours are not what is under test.
vi.mock('./chat/ChatInput', () => ({ ChatInput: () => <textarea aria-label="composer" /> }));
vi.mock('./chat/MessageList', () => ({ MessageList: () => null }));
vi.mock('./chat/ChatDisclaimer', () => ({ ChatDisclaimer: () => null }));
vi.mock('./chat/DragContextDemo', () => ({ DragContextDemo: () => null }));
vi.mock('./chat/SiteScanningScreen', () => ({ SiteScanningScreen: () => null }));
vi.mock('./announcements/WhatsNew', () => ({ WhatsNew: () => null }));
vi.mock('./panels/BrowserPreviewPanel', () => ({ BrowserPreviewPanel: () => null }));

const track = vi.hoisted(() => ({ calls: [] as Array<[string, ...unknown[]]> }));
vi.mock('../utils/analytics', () => ({
  analytics: {
    firstRunSuggestionsShown: () => track.calls.push(['shown']),
    firstRunSuggestionClicked: (id: string) => track.calls.push(['clicked', id]),
    firstRunSuggestionsToggled: (enabled: boolean, source: string) => track.calls.push(['toggled', enabled, source]),
  },
}));

// jsdom has no ResizeObserver, which the open-conversation layout measures with.
class ResizeObserverStub { observe() {} unobserve() {} disconnect() {} }
(globalThis as { ResizeObserver?: unknown }).ResizeObserver ??= ResizeObserverStub;

import { ChatArea } from './ChatArea';
import { chatInputBus } from '../services/chatInputBus';
import {
  FIRST_RUN_MODE_KEY, FIRST_RUN_SUGGESTIONS, resetFirstRunModeForTests,
} from '../services/firstRunSuggestions';

const catalog = en as Record<string, string>;

/** A welcome screen: connected, nothing typed, nothing loading. */
function welcome(overrides: Chat = {}): Chat {
  return {
    connectionStatus: 'connected', messages: [], isProcessing: false, isStreaming: false, browserPreview: null,
    currentConversation: null, isLoadingMessages: false, credits: { credits: 500 },
    isAutoScanning: false, autoScanEligible: false,
    ...overrides,
  };
}
const openChat = (): Chat => welcome({
  messages: [{ role: 'user', content: 'Add an About page' }],
  currentConversation: { id: 'c1' },
});
const cards = () => document.querySelectorAll('[data-suggestion-id]');
const shownCount = () => track.calls.filter((c) => c[0] === 'shown').length;
const mount = (c: Chat) => { chat.value = c; return render(<ChatArea />); };

beforeEach(() => { localStorage.clear(); sessionStorage.clear(); resetFirstRunModeForTests(); track.calls.length = 0; });
afterEach(cleanup);

describe('when the first-run cards show', () => {
  it('the blank New task screen shows all three, with the normal composer', () => {
    mount(welcome());
    expect(cards()).toHaveLength(3);
    expect(screen.getByLabelText('composer')).toBeTruthy();
  });

  it('shows nothing when out of credits', () => {
    mount(welcome({ credits: { credits: 0 } }));
    expect(cards()).toHaveLength(0);
  });

  it('is not shown in an open conversation, only on the welcome screen', () => {
    mount(openChat());
    expect(cards()).toHaveLength(0);
  });

  it('comes back on a later New task after the person has written messages', () => {
    const view = mount(welcome());
    chat.value = openChat();
    view.rerender(<ChatArea />);
    expect(cards()).toHaveLength(0);
    chat.value = welcome();
    view.rerender(<ChatArea />);
    expect(cards()).toHaveLength(3);
  });
});

describe('clicking a card', () => {
  for (const s of FIRST_RUN_SUGGESTIONS) {
    it(`"${s.id}" puts its prompt in the composer through chatInputBus.starter, and does not send it`, () => {
      mount(welcome());
      const got: Array<[string, { submit?: boolean; starter?: boolean } | undefined]> = [];
      const off = chatInputBus.subscribe((text, opts) => got.push([text, opts]));
      try {
        fireEvent.click(document.querySelector(`[data-suggestion-id="${s.id}"]`) as HTMLElement);
      } finally { off(); }
      expect(got).toEqual([[catalog[s.promptKey], { starter: true }]]);
      expect(got[0][1]?.submit).toBeUndefined();
      expect(track.calls).toContainEqual(['clicked', s.id]);
    });
  }

  it('the cards stay after a click, so another can be tried before sending', () => {
    mount(welcome());
    fireEvent.click(document.querySelector('[data-suggestion-id="redesign"]') as HTMLElement);
    expect(cards()).toHaveLength(3);
  });

  it('reports a view once, with no prompt text', () => {
    const view = mount(welcome());
    view.rerender(<ChatArea />);
    expect(shownCount()).toBe(1);
    fireEvent.click(document.querySelector('[data-suggestion-id="build-page"]') as HTMLElement);
    for (const call of track.calls) expect(JSON.stringify(call)).not.toMatch(/Build a new page/);
  });
});

describe('the view event follows what was actually rendered', () => {
  it('is not reported for an open conversation, where the cards never render', () => {
    mount(openChat());
    expect(shownCount()).toBe(0);
  });

  it('is not reported when switched off or out of credits', () => {
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'off');
    mount(welcome());
    expect(shownCount()).toBe(0);
    cleanup();
    localStorage.clear(); resetFirstRunModeForTests();
    mount(welcome({ credits: { credits: 0 } }));
    expect(shownCount()).toBe(0);
  });

  it('counts the first real view after an open conversation, and each later New task', () => {
    const view = mount(openChat());
    expect(shownCount()).toBe(0);
    chat.value = welcome();
    view.rerender(<ChatArea />);
    expect(shownCount()).toBe(1);
    chat.value = openChat();
    view.rerender(<ChatArea />);
    expect(shownCount()).toBe(1);
    chat.value = welcome();
    view.rerender(<ChatArea />);
    expect(shownCount()).toBe(2);
  });
});

describe('the on/off choice (set in Settings, no links on the welcome screen)', () => {
  it('a person who switched them on gets the cards', () => {
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'on');
    mount(welcome());
    expect(cards()).toHaveLength(3);
  });

  it('a person who switched them off sees no cards', () => {
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'off');
    mount(welcome());
    expect(cards()).toHaveLength(0);
    expect(screen.getByLabelText('composer')).toBeTruthy();
  });

  it('out of credits: no cards even if switched on', () => {
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'on');
    mount(welcome({ credits: { credits: 0 } }));
    expect(cards()).toHaveLength(0);
  });

  it('there is no Hide or Show suggestions link anywhere on the welcome screen', () => {
    for (const mode of ['on', 'off', null] as const) {
      cleanup(); localStorage.clear(); resetFirstRunModeForTests();
      if (mode) localStorage.setItem(FIRST_RUN_MODE_KEY, mode);
      mount(welcome());
      expect(screen.queryByText('Hide suggestions')).toBeNull();
      expect(screen.queryByText('Show suggestions')).toBeNull();
    }
  });
});
