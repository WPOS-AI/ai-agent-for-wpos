/**
 * The "WPOS credits are not available" problem is shown in the notification slot above the chat input,
 * under one shared id. Only the main Site Agents panel may push it and, when it goes away, dismiss it.
 * The "Add an assistant" wizard tab renders the same panel in mode="new"; closing that tab must not
 * dismiss the banner the main panel still needs.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render, waitFor } from '@testing-library/react';

const pushNotification = vi.fn();
const dismissNotification = vi.fn();
const get = vi.fn();

vi.mock('../../../context/ChatContext', () => ({
  useChat: () => ({ pushNotification, dismissNotification }),
}));
vi.mock('../../../services/receptionistApi', () => ({
  receptionistApi: { get: (...a: unknown[]) => get(...a), select: vi.fn() },
  errorText: (_e: unknown, fallback: string) => fallback,
}));
vi.mock('../../../utils/handoff', () => ({ isHandoffLocked: () => false }));
// A stable `t`, like the real hook: a new function every render would re-run the panel's load effect forever.
vi.mock('../../../i18n/react', () => {
  const t = (k: string) => k;
  return { useT: () => ({ t }) };
});
vi.mock('./Setup', () => ({ Setup: () => <div data-testid="wizard" /> }));
vi.mock('./TestChat', () => ({ TestChat: () => null }));
vi.mock('./VoiceSection', () => ({ VoiceSection: () => null }));
vi.mock('./sections', async () => {
  const Stub = () => null;
  return {
    Appearance: Stub, Behaviour: Stub, Conversations: Stub, Leads: Stub, QualityChecks: Stub, Routing: Stub,
    SkillsSection: Stub, ExperiencesSection: Stub, BotProtection: Stub,
    OUTCOME_TONE: {}, salesLine: () => ({ count: 0 }),
    diffDraft: () => ({}), draftFrom: () => ({ theme: {} }),
  };
});

import { ReceptionistPanel, panelIsShown } from './ReceptionistPanel';

// An agent that cannot answer: the engine found no key and no other way to pay.
const brokenState = {
  connected: true,
  agent: { id: 'a1', name: 'Site Agent', template: 'custom', status: 'live', accent_color: '#c2255c', skills: [], monthly_cap_usd: 25, supply_mode: 'wpos' },
  agents: [{ id: 'a1', name: 'Site Agent', template: 'custom', status: 'live', shown: true }],
  show_on_site: true, site_url: 'https://example.test/', lead_counts: { new: 0, contacted: 0, won: 0, lost: 0 },
  usage: { supply: { mode: null, reason: 'wpos_supply_unconfigured' }, outcomes: {}, month: {}, daily: [], knowledge: { documents: 0, chunks: 0, lastSync: null } },
  keys: null, error: '',
};

// jsdom has no layout, so these element methods do not exist there.
Element.prototype.scrollTo = (() => {}) as never;
Element.prototype.scrollIntoView = (() => {}) as never;

beforeEach(() => {
  pushNotification.mockReset();
  dismissNotification.mockReset();
  get.mockReset().mockResolvedValue(brokenState);
});
afterEach(cleanup);

describe('the shared "credits not available" banner', () => {
  it('the main panel pushes it, and dismisses it when it goes away', async () => {
    const view = render(<ReceptionistPanel />);
    await waitFor(() => expect(pushNotification).toHaveBeenCalledTimes(1));
    expect(pushNotification).toHaveBeenCalledWith(expect.objectContaining({ id: 'site-agent-supply', type: 'error' }));
    view.unmount();
    expect(dismissNotification).toHaveBeenCalledWith('site-agent-supply');
  });

  it('the wizard tab never pushes it, so closing the wizard cannot dismiss the main panel\'s banner', async () => {
    const view = render(<ReceptionistPanel mode="new" />);
    await waitFor(() => expect(get).toHaveBeenCalled());
    await waitFor(() => expect(view.getByTestId('wizard')).toBeInTheDocument());
    expect(pushNotification).not.toHaveBeenCalled();
    view.unmount();
    expect(dismissNotification).not.toHaveBeenCalled();
  });

  it('the wizard tab does not poll for fresh numbers', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      render(<ReceptionistPanel mode="new" />);
      await waitFor(() => expect(get).toHaveBeenCalledTimes(1));
      await vi.advanceTimersByTimeAsync(95_000);
      expect(get).toHaveBeenCalledTimes(1);
    } finally {
      vi.useRealTimers();
    }
  });

  it('the main panel refreshes every 30s, but not while it is hidden behind another tab', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      const view = render(<ReceptionistPanel />);
      await waitFor(() => expect(get).toHaveBeenCalledTimes(1));
      await vi.advanceTimersByTimeAsync(31_000);
      expect(get).toHaveBeenCalledTimes(2);
      // The right panel keeps inactive tabs mounted and hides them with visibility: hidden.
      const root = view.container.querySelector('.rcp') as HTMLElement;
      root.style.visibility = 'hidden';
      await vi.advanceTimersByTimeAsync(95_000);
      expect(get).toHaveBeenCalledTimes(2);
      root.style.visibility = '';
      await vi.advanceTimersByTimeAsync(31_000);
      expect(get).toHaveBeenCalledTimes(3);
    } finally {
      vi.useRealTimers();
    }
  });

  it('panelIsShown: shown unless hidden by visibility or display; not-yet-mounted counts as shown', () => {
    expect(panelIsShown(null)).toBe(true);
    const el = document.createElement('div');
    expect(panelIsShown(el)).toBe(true); // not connected yet
    document.body.appendChild(el);
    expect(panelIsShown(el)).toBe(true);
    el.style.visibility = 'hidden';
    expect(panelIsShown(el)).toBe(false);
    el.style.visibility = '';
    el.style.display = 'none';
    expect(panelIsShown(el)).toBe(false);
    el.remove();
  });
});
