/**
 * The hosting connect dialog's OAuth sign-in wait. The popup is another window,
 * so the dialog cannot read it: it listens for a message from the completion
 * page and, as the source of truth, polls the provider list for a fresh
 * connection. Pins what is believed (this site's origin for success), what ends
 * the wait (cancel, timeout) and what must NOT count as a connect (a message from
 * another origin, a token refresh that only touches updated_at).
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const api = vi.hoisted(() => ({
  startHostingOAuth: vi.fn(),
  listHostingProviders: vi.fn(),
  connectHostingProvider: vi.fn(),
}));

vi.mock('../../services/hostingApi', async (orig) => ({
  ...(await orig<typeof import('../../services/hostingApi')>()),
  ...api,
}));

import { HostingSetupModal } from './HostingConnectors';
import type { HostingProvider } from '../../services/hostingApi';

const connection = (over: Record<string, string> = {}) => ({
  label: null,
  status: 'connected',
  connectedAt: 't0',
  updatedAt: 't0',
  lastVerifiedAt: 'v0',
  ...over,
});

const provider = (conn: HostingProvider['connection'] = null): HostingProvider => ({
  id: 'digitalocean',
  label: 'DigitalOcean',
  docsUrl: 'https://docs.test',
  oauth: true,
  fields: [{ name: 'apiToken', label: 'Personal access token', secret: true, help: null }],
  tools: [],
  connection: conn,
});

const popup = { location: { href: '' }, closed: false, close: vi.fn() };
const onClose = vi.fn();
const onConnected = vi.fn();

const message = (data: unknown, origin: string) =>
  act(() => { window.dispatchEvent(new MessageEvent('message', { data, origin })); });
const done = { type: 'wpcursor-hosting-oauth' /* LegacyProtocol HOSTING_OAUTH_MESSAGE: the backend posts this name */, ok: true, message: 'Connected' };

async function openAndSignIn(p: HostingProvider = provider()) {
  const view = render(<HostingSetupModal provider={p} onClose={onClose} onConnected={onConnected} />);
  fireEvent.click(screen.getByRole('button', { name: /sign in with DigitalOcean/i }));
  await waitFor(() => expect(popup.location.href).toBe('https://provider.test/authorize'));
  return view;
}

beforeEach(() => {
  popup.location.href = '';
  popup.closed = false;
  popup.close.mockReset();
  onClose.mockReset();
  onConnected.mockReset();
  api.startHostingOAuth.mockReset().mockResolvedValue('https://provider.test/authorize');
  api.listHostingProviders.mockReset().mockResolvedValue([provider()]);
  vi.spyOn(window, 'open').mockReturnValue(popup as unknown as Window);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe('HostingSetupModal OAuth sign-in', () => {
  it('says so when the browser blocks the popup, and asks the backend nothing', async () => {
    vi.spyOn(window, 'open').mockReturnValue(null);
    render(<HostingSetupModal provider={provider()} onClose={onClose} onConnected={onConnected} />);
    fireEvent.click(screen.getByRole('button', { name: /sign in with DigitalOcean/i }));

    expect(await screen.findByText(/blocked the sign-in window/i)).toBeInTheDocument();
    expect(api.startHostingOAuth).not.toHaveBeenCalled();
    expect(onConnected).not.toHaveBeenCalled();
  });

  it('ignores a success message from another origin', async () => {
    await openAndSignIn();
    message(done, 'https://evil.test');

    expect(onConnected).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: /waiting for you to finish/i })).toBeInTheDocument();
  });

  it("connects on a success message from this site's own origin, and closes the popup", async () => {
    await openAndSignIn();
    message(done, window.location.origin);

    await waitFor(() => expect(onConnected).toHaveBeenCalledTimes(1));
    expect(popup.close).toHaveBeenCalled();
  });

  it("shows a failure the backend's page reports, without connecting", async () => {
    await openAndSignIn();
    message({ type: 'wpcursor-hosting-oauth' /* LegacyProtocol HOSTING_OAUTH_MESSAGE: the backend posts this name */, ok: false, message: 'DigitalOcean refused the token' }, 'https://api.test');

    expect(await screen.findByText('DigitalOcean refused the token')).toBeInTheDocument();
    expect(onConnected).not.toHaveBeenCalled();
  });

  it('cancels the wait when the dialog is closed, and a late message does nothing', async () => {
    const { unmount } = await openAndSignIn();
    fireEvent.click(screen.getByRole('button', { name: /cancel/i }));
    expect(onClose).toHaveBeenCalled();
    // The parent drops the dialog on close; that unmount is what ends the wait.
    unmount();

    await waitFor(() => expect(popup.close).toHaveBeenCalled());
    message(done, window.location.origin);
    expect(onConnected).not.toHaveBeenCalled();
  });
});

describe('HostingSetupModal OAuth polling', () => {
  beforeEach(() => { vi.useFakeTimers({ shouldAdvanceTime: true }); });

  const advance = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });

  it('connects when the provider list shows a connection verified after the click', async () => {
    const before = provider(connection());
    api.listHostingProviders.mockResolvedValue([provider(connection({ lastVerifiedAt: 'v1' }))]);
    await openAndSignIn(before);
    await advance(2100);

    await waitFor(() => expect(onConnected).toHaveBeenCalledTimes(1));
  });

  it('does not treat a token refresh (updated_at only) as a new connection', async () => {
    const before = provider(connection());
    api.listHostingProviders.mockResolvedValue([provider(connection({ updatedAt: 't1' }))]);
    await openAndSignIn(before);
    await advance(6100);

    expect(api.listHostingProviders).toHaveBeenCalled();
    expect(onConnected).not.toHaveBeenCalled();
  });

  it('gives up after three minutes with a clear message', async () => {
    await openAndSignIn();
    await advance(3 * 60 * 1000 + 4000);

    expect(await screen.findByText(/timed out/i)).toBeInTheDocument();
    expect(onConnected).not.toHaveBeenCalled();
  });
});
