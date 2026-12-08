/**
 * Out-of-credits modal: alongside "Add credits", a secondary referral action
 * ("Invite anyone, get 5,000 credits") for whoever can top up the
 * account. Withheld, like the buy button, from members who cannot buy.
 */
import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const chat = vi.hoisted(() => ({
  credits: { credits: 0 } as { credits: number } | null,
  creditsExhaustedNonce: 0,
  agentSupply: null as { mode: 'byok' | 'wpos' | 'none'; kind: string | null } | null,
}));

vi.mock('../../context/ChatContext', () => ({
  useChat: () => chat,
}));

const layout = vi.hoisted(() => ({
  setSettingsInitialTab: vi.fn(),
  setActiveRightPanel: vi.fn(),
  setRightPanelOpen: vi.fn(),
}));
vi.mock('../../context/LayoutContext', () => ({ useLayout: () => layout }));

import { CreditsExhaustedModal } from './CreditsExhaustedModal';
import { OPEN_REFERRALS_EVENT } from '../../hooks/useOpenReferrals';

const opened: Event[] = [];
window.addEventListener(OPEN_REFERRALS_EVENT, (e) => opened.push(e));

const ACTION = 'Invite anyone, get 5,000 credits';

let openSpy: MockInstance<typeof window.open>;
beforeEach(() => {
  chat.credits = { credits: 0 };
  chat.agentSupply = null;
  window.wposConfig = undefined;
  openSpy = vi.spyOn(window, 'open').mockImplementation(() => null);
  Object.values(layout).forEach((f) => f.mockReset());
});
afterEach(() => {
  cleanup();
  openSpy.mockRestore();
  window.wposConfig = undefined;
});

describe('CreditsExhaustedModal referral action', () => {
  it('shows the referral action after "Add credits" when out of credits and allowed to buy', () => {
    window.wposConfig = { canBuyCredits: '1', memberRole: 'owner' } as typeof window.wposConfig;
    render(<CreditsExhaustedModal />);
    const buy = screen.getByRole('button', { name: /Add credits/ });
    const referral = screen.getByRole('button', { name: ACTION });
    expect(buy.compareDocumentPosition(referral) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.queryByText(/free credits/i)).toBeNull();
  });

  it('shows it when the buy permission is unknown (cold start)', () => {
    render(<CreditsExhaustedModal />);
    expect(screen.getByRole('button', { name: ACTION })).toBeInTheDocument();
  });

  it('opens Settings → Referrals in the plugin and closes itself', () => {
    render(<CreditsExhaustedModal />);
    fireEvent.click(screen.getByRole('button', { name: ACTION }));
    expect(opened.length, 'App reveals Settings → Referrals on this event').toBe(1);
    expect(openSpy, 'no dashboard tab — the programme lives in the plugin').not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: ACTION }), 'the modal gets out of the way').toBeNull();
  });

  it('is hidden from members who cannot buy credits', () => {
    window.wposConfig = { canBuyCredits: '0', memberRole: 'operator' } as typeof window.wposConfig;
    render(<CreditsExhaustedModal />);
    expect(screen.getByText("You're out of credits")).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: ACTION })).toBeNull();
    expect(screen.queryByRole('button', { name: /Add credits/ })).toBeNull();
  });

  it('is hidden from a manager who can buy but does not own the referral link', () => {
    window.wposConfig = { canBuyCredits: '1', memberRole: 'manager' } as typeof window.wposConfig;
    render(<CreditsExhaustedModal />);
    expect(screen.getByRole('button', { name: /Add credits/ }), 'positive control: they can still buy').toBeInTheDocument();
    expect(screen.queryByRole('button', { name: ACTION })).toBeNull();
  });

  it('does not render while credits remain', () => {
    chat.credits = { credits: 10 };
    render(<CreditsExhaustedModal />);
    expect(screen.queryByRole('button', { name: ACTION })).toBeNull();
  });
});

describe('CreditsExhaustedModal on the workspace\'s own key', () => {
  it('stays closed when turns run on the workspace\'s own key', () => {
    chat.agentSupply = { mode: 'byok', kind: 'anthropic_api_key' };
    render(<CreditsExhaustedModal />);
    expect(screen.queryByText("You're out of credits")).toBeNull();
  });

  it('still opens on WPOS credits', () => {
    chat.agentSupply = { mode: 'wpos', kind: null };
    render(<CreditsExhaustedModal />);
    expect(screen.getByText("You're out of credits")).toBeInTheDocument();
  });
});
