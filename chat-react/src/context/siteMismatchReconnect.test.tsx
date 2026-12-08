/**
 * Pins what the page does when the backend says
 * "Site ID does not match authenticated session" during the MCP handshake.
 *
 * The bug (QA): support transferred a site to another workspace while a
 * conversation was open. The page kept the OLD site id, its session belonged to
 * something else, and the user was left in a dead chat under a red banner —
 * never taken to the reconnect (Welcome) screen a revoked licence gets.
 *
 * The contract: reload once to pick up fresh identity; if the mismatch is still
 * there, show the reconnect screen. Never reload twice in a row.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const connect = vi.fn(() => Promise.resolve());
const disconnect = vi.fn();
const suspendReconnect = vi.fn();
const resumeReconnect = vi.fn();
const retryMcpSetupSilently = vi.fn(() => false);
const setupMcp = vi.fn();

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    handlers.get(type)!.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: () => () => {},
  onFlush: () => () => {},
  onDisconnect: () => () => {},
  onError: () => () => {},
  connect,
  disconnect,
  suspendReconnect,
  resumeReconnect,
  retryMcpSetupSilently,
  setupMcp,
  renewToken: () => Promise.resolve('fresh-token'),
  conversationId: null,
};

const fakeWs = new Proxy(base, {
  get(target, prop) {
    if (prop in target) return target[prop as string];
    return () => undefined;
  },
});

vi.mock('@/services/websocket', () => ({
  WebSocketService: class {},
  getWebSocketService: () => fakeWs,
  destroyWebSocketService: () => {},
}));

// Observe the reload without navigating jsdom; keep every other helper real.
const reloadPage = vi.fn();
vi.mock('@/services/siteIdentity', async (orig) => ({
  ...(await orig<typeof import('@/services/siteIdentity')>()),
  reloadPage: () => reloadPage(),
}));

const okJson = () =>
  Promise.resolve({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve({}),
    text: () => Promise.resolve('{}'),
  } as unknown as Response);

import { ChatProvider, useChat } from '@/context/ChatContext';
import { LayoutProvider } from '@/context/LayoutContext';
import { SITE_MISMATCH_GUARD_KEY } from '@/services/siteIdentity';

let ctx: ReturnType<typeof useChat> | null = null;
function Probe() {
  ctx = useChat();
  return null;
}

const renderChat = () => {
  render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
      </ChatProvider>
    </LayoutProvider>,
  );
  connect.mockClear();
};

const MISMATCH = 'Site ID does not match authenticated session';
const mismatch = () => act(() => { emit('mcp_setup_error', { error: MISMATCH }); });

beforeEach(() => {
  handlers.clear();
  ctx = null;
  for (const spy of [connect, disconnect, suspendReconnect, resumeReconnect, retryMcpSetupSilently, setupMcp, reloadPage]) spy.mockClear();
  sessionStorage.clear();
  vi.stubGlobal('fetch', vi.fn(okJson));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'test-token',
    restUrl: 'http://localhost/wp-json/',
    pluginUrl: 'http://localhost/plugin/',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  sessionStorage.clear();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a site-identity mismatch in an open chat', () => {
  it('reloads once for fresh identity, and stops reconnecting first', () => {
    renderChat();
    mismatch();

    expect(reloadPage).toHaveBeenCalledTimes(1);
    expect(suspendReconnect).toHaveBeenCalled();
    expect(disconnect).toHaveBeenCalled();
    expect(sessionStorage.getItem(SITE_MISMATCH_GUARD_KEY)).toBeTruthy();
    // Not yet the reconnect screen: the reload may well fix a merely stale page.
    expect(ctx!.licenseInvalid).toBe(false);
    expect(sessionStorage.getItem('ewb-license-invalid')).toBeNull();
  });

  it('shows the reconnect screen when it is still mismatched after that reload', () => {
    // What the page finds right after our own reload: the guard is set.
    sessionStorage.setItem(SITE_MISMATCH_GUARD_KEY, String(Date.now()));
    renderChat();
    mismatch();

    expect(reloadPage).not.toHaveBeenCalled(); // never a reload loop
    expect(ctx!.licenseInvalid).toBe(true);
    expect(sessionStorage.getItem('ewb-license-invalid')).toBe('1'); // a reload goes straight there
    expect(suspendReconnect).toHaveBeenCalled();
    expect(disconnect).toHaveBeenCalled();
    expect(connect).not.toHaveBeenCalled();
  });

  it('does not retry the handshake silently or ask the site to resync: neither can fix it', () => {
    renderChat();
    mismatch();
    expect(retryMcpSetupSilently).not.toHaveBeenCalled();
  });

  it('forgets the guard once the handshake succeeds, so a later workspace change is handled too', () => {
    renderChat();
    mismatch();
    expect(reloadPage).toHaveBeenCalledTimes(1);

    act(() => { emit('mcp_setup_complete'); });
    expect(sessionStorage.getItem(SITE_MISMATCH_GUARD_KEY)).toBeNull();

    mismatch();
    expect(reloadPage).toHaveBeenCalledTimes(2);
  });

  it('leaves every other MCP setup error on its normal path', () => {
    renderChat();
    act(() => { emit('mcp_setup_error', { error: 'MCP server failed to start' }); });

    expect(reloadPage).not.toHaveBeenCalled();
    expect(ctx!.licenseInvalid).toBe(false);
    expect(suspendReconnect).not.toHaveBeenCalled();
    expect(retryMcpSetupSilently).toHaveBeenCalled(); // the ordinary handling ran
  });
});
