/**
 * Credits readout: names the workspace's own AI provider key when turns run on
 * it, and shows the credit balance otherwise (including older backends that
 * don't report what pays).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render, screen } from '@testing-library/react';

const chat = vi.hoisted(() => ({
  credits: { credits: 1234, plan: 'pro' } as { credits: number; plan: string } | null,
  agentSupply: null as { mode: 'byok' | 'subscription' | 'wpos' | 'none'; kind: string | null } | null,
}));
vi.mock('../context/ChatContext', () => ({ useChat: () => chat }));

import { CreditsIndicator } from './CreditsIndicator';

afterEach(() => {
  cleanup();
  chat.agentSupply = null;
});

describe('CreditsIndicator', () => {
  it('shows the balance when the backend does not report a payer', () => {
    render(<CreditsIndicator />);
    expect(screen.getByText((1234).toLocaleString())).toBeInTheDocument();
  });

  it('shows the balance on WPOS credits', () => {
    chat.agentSupply = { mode: 'wpos', kind: null };
    render(<CreditsIndicator />);
    expect(screen.getByText((1234).toLocaleString())).toBeInTheDocument();
  });

  it('names the Anthropic key when running on it', () => {
    chat.agentSupply = { mode: 'byok', kind: 'anthropic_api_key' };
    const { container } = render(<CreditsIndicator />);
    expect(screen.getByText('Your Anthropic key')).toBeInTheDocument();
    expect(container.firstElementChild).toHaveAttribute('title', "Running on your Anthropic key. Turns on it don't use WPOS credits.");
  });

  it('names the OpenAI key when running on it', () => {
    chat.agentSupply = { mode: 'byok', kind: 'openai_api_key' };
    render(<CreditsIndicator />);
    expect(screen.getByText('Your OpenAI key')).toBeInTheDocument();
  });

  it('names the person\'s own Claude plan when running on it', () => {
    chat.agentSupply = { mode: 'subscription', kind: 'claude_subscription' };
    const { container } = render(<CreditsIndicator />);
    expect(screen.getByText('Your Claude plan')).toBeInTheDocument();
    expect(container.firstElementChild).toHaveAttribute('data-supply', 'subscription');
  });
});
