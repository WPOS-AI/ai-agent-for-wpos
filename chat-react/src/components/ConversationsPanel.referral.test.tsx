/**
 * Referral card in the left rail ("Get 5,000 credits"): always shown above the
 * context footer, purple while the balance is below 500 credits, that opens Settings → Referrals in the right panel,
 * where the whole programme lives. Hidden in demo mode and for workspace members who don't own the account.
 */
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const state = vi.hoisted(() => ({ demo: false }));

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
  selectConversation: vi.fn(() => Promise.resolve()),
  credits: { credits: 120, plan: 'pro' } as { credits: number; plan: string } | null,
};

vi.mock('../context/ChatContext', () => ({
  useChat: () => chat,
  get DEMO_MODE() { return state.demo; },
}));
const layout = vi.hoisted(() => ({
  setSettingsInitialTab: vi.fn(),
  setActiveRightPanel: vi.fn(),
  setRightPanelOpen: vi.fn(),
}));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => new Proxy({ conversationsOpen: true, ...layout }, {
    get: (t, p) => (p in t ? (t as Record<string | symbol, unknown>)[p] : () => undefined),
  }),
}));

import { ConversationsPanel } from './ConversationsPanel';
import { OPEN_REFERRALS_EVENT } from '../hooks/useOpenReferrals';

const card = () => screen.getByText('Get 5,000 credits').closest('[role="button"]') as HTMLElement;

let openSpy: MockInstance<typeof window.open>;
beforeEach(() => {
  state.demo = false;
  chat.credits = { credits: 120, plan: 'pro' };
  window.wposConfig = undefined;
  openSpy = vi.spyOn(window, 'open').mockImplementation(() => null);
  Object.values(layout).forEach((f) => f.mockReset());
  opened.length = 0;
});

/* App.tsx reveals the right panel on this event — on the empty screen the
   panel is not mounted, so layout setters alone showed nothing. */
const opened: Event[] = [];
window.addEventListener(OPEN_REFERRALS_EVENT, (e) => opened.push(e));
const openedReferralsTab = () => {
  expect(opened.length, 'the reveal event must fire').toBeGreaterThan(0);
};
afterEach(() => {
  cleanup();
  openSpy.mockRestore();
  window.wposConfig = undefined;
});

describe('referral card', () => {
  it('renders with the payout copy', () => {
    render(<ConversationsPanel />);
    expect(screen.getByText('Get 5,000 credits')).toBeInTheDocument();
    expect(screen.getByText('Invite anyone')).toBeInTheDocument();
  });

  it('is purple just below 500 credits', () => {
    chat.credits = { credits: 499, plan: 'pro' };
    render(<ConversationsPanel />);
    expect(card()).toHaveAttribute('data-highlight');
  });

  it('still shows at 500 credits or more, but not purple', () => {
    chat.credits = { credits: 500, plan: 'pro' };
    render(<ConversationsPanel />);
    expect(card()).not.toHaveAttribute('data-highlight');
  });

  it('still shows while the balance is unknown, not purple', () => {
    chat.credits = null;
    render(<ConversationsPanel />);
    expect(card()).not.toHaveAttribute('data-highlight');
  });

  it('opens Settings → Referrals in the plugin on click, not a dashboard tab', () => {
    render(<ConversationsPanel />);
    fireEvent.click(card());
    openedReferralsTab();
    expect(openSpy, 'the programme lives in the plugin now').not.toHaveBeenCalled();
  });

  it('opens on Enter and Space too', () => {
    render(<ConversationsPanel />);
    fireEvent.keyDown(card(), { key: 'Enter' });
    fireEvent.keyDown(card(), { key: ' ' });
    expect(opened.length).toBe(2);
    openedReferralsTab();
  });

  it('is hidden in demo mode', () => {
    state.demo = true;
    render(<ConversationsPanel />);
    expect(screen.queryByText('Get 5,000 credits')).toBeNull();
    expect(screen.queryByLabelText('Get 5,000 credits')).toBeNull();
  });

  it('is shown to the owner', () => {
    window.wposConfig = { memberRole: 'owner' } as typeof window.wposConfig;
    render(<ConversationsPanel />);
    expect(screen.getByText('Get 5,000 credits')).toBeInTheDocument();
  });

  it('is hidden from workspace members who are not the owner', () => {
    window.wposConfig = { memberRole: 'operator' } as typeof window.wposConfig;
    render(<ConversationsPanel />);
    expect(screen.queryByText('Get 5,000 credits')).toBeNull();
  });
});
