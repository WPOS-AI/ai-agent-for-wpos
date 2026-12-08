import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { AgentsContent } from './AgentsContent';

const snapshot = {
  enabled: true, fleet_allowed: true, paused: false, licensed: true,
  endpoint: 'https://site.test/wp-json/mcp', server: { name: 'wpos', version: '1' },
  tokens: [], scopes: ['read', 'write'], max_tokens: 5, clients: {},
};

vi.mock('../../services/mcpAccessApi', () => ({
  mcpAccessApi: {
    get: vi.fn(() => Promise.resolve(snapshot)),
    createToken: vi.fn(() => Promise.resolve({
      token: 'wpos_mcp_SECRET-TOKEN-VALUE',
      row: { id: 't1', name: 'Laptop', scope: 'write', prefix: 'wpos_mcp_SE', created_at: 0, created_by: 1, last_used_at: null, last_used_ip: null, calls: 0, revoked_at: null },
      endpoint: snapshot.endpoint,
      clients: { cc: { label: 'Claude Code', snippet: 'claude mcp add wpos --header "Authorization: Bearer wpos_mcp_SECRET-TOKEN-VALUE"' } },
      message: 'ok',
    })),
  },
}));

afterEach(() => {
  cleanup();
  delete (window as any).wposConfig;
});

describe('AgentsContent features.site_mcp gating', () => {
  it('renders in the full edition (features missing or site_mcp unset)', async () => {
    render(<AgentsContent />);
    expect(await screen.findByPlaceholderText('e.g. Claude Code on my laptop')).toBeTruthy();
    cleanup();
    (window as any).wposConfig = { features: {} };
    render(<AgentsContent />);
    expect(await screen.findByPlaceholderText('e.g. Claude Code on my laptop')).toBeTruthy();
  });

  it('renders nothing in the free edition (site_mcp false)', () => {
    (window as any).wposConfig = { features: { site_mcp: false } };
    const { container } = render(<AgentsContent />);
    expect(container.innerHTML).toBe('');
  });
});

describe('AgentsContent session-replay masking', () => {
  it('masks the one-time token reveal, which is plain text rather than an input', async () => {
    render(<AgentsContent />);
    const name = await screen.findByPlaceholderText('e.g. Claude Code on my laptop');
    await waitFor(() => expect((name as HTMLInputElement).disabled).toBe(false));
    fireEvent.change(name, { target: { value: 'Laptop' } });
    fireEvent.click(screen.getByRole('button', { name: /Create token/ }));

    const tokenText = await screen.findAllByText(/SECRET-TOKEN-VALUE/);
    expect(tokenText.length).toBeGreaterThan(0);
    for (const el of tokenText) expect(el.closest('[data-ph-mask]')).not.toBeNull();
  });
});
