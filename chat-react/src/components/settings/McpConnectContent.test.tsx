import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { McpConnectContent, mcpConnectUrl } from './McpConnectContent';

const URL_ = 'https://api.example.test/api/connect/mcp';

afterEach(() => {
  cleanup();
  delete (window as any).wposConfig;
});

describe('McpConnectContent (free edition: hosted MCP)', () => {
  it('renders nothing when the build does not offer it (full edition: no / empty mcpConnect)', () => {
    for (const cfg of [undefined, { mcpConnect: null }, { mcpConnect: '' }, { mcpConnect: { url: 'javascript:alert(1)' } }]) {
      (window as any).wposConfig = cfg;
      expect(mcpConnectUrl()).toBeNull();
      const { container } = render(<McpConnectContent />);
      expect(container.innerHTML).toBe('');
      cleanup();
    }
  });

  it('shows the URL, per-client steps with ready-to-paste snippets, and the email + code sign-in', () => {
    (window as any).wposConfig = { mcpConnect: { url: URL_ }, licenseValid: '1' };
    render(<McpConnectContent />);
    expect(screen.getAllByText(URL_).length).toBeGreaterThan(0);
    expect(screen.getByText(/"url": "https:\/\/api\.example\.test\/api\/connect\/mcp"/)).toBeTruthy();
    expect(screen.getByText(`claude mcp add --transport http wpos ${URL_}`)).toBeTruthy();
    for (const name of ['Claude', 'ChatGPT', 'Cursor', 'Claude Code']) expect(screen.getByText(name)).toBeTruthy();
    expect(screen.getByText(/6-digit code/)).toBeTruthy();
    expect(screen.getAllByRole('button', { name: /Copy/ }).length).toBe(3);
    // No upsell, nothing locked.
    expect(document.body.textContent || '').not.toMatch(/upgrade|unlock|\bPro\b/i);
    expect(screen.queryByRole('status')).toBeNull();
  });

  it('says to connect the site first when it has no WPOS connection, without locking anything', () => {
    (window as any).wposConfig = { mcpConnect: { url: URL_ }, licenseValid: '0' };
    render(<McpConnectContent />);
    expect(screen.getByRole('status').textContent).toMatch(/Connect this site to WPOS first/);
    expect(screen.getAllByText(URL_).length).toBeGreaterThan(0);
  });
});
