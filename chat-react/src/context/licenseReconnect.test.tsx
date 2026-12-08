/**
 * Pins what a rejected WebSocket handshake is allowed to do to a LICENSED site.
 *
 * The bug this suite guards (Atif, QA: "a site is already connected, then out of
 * nowhere it shows 'Time to reconnect — your license key was removed'"):
 * ChatContext treated a single `auth_error` frame as proof the license had been
 * revoked. It isn't. The connection JWT the page is rendered with lives ~15
 * minutes and a chat tab lives for hours, so ANY reconnect past that window
 * (laptop sleep, backend deploy, dropped wifi) arrived with a dead token, got
 * rejected, and stranded a paying customer on the license screen — with their
 * key still perfectly valid in Settings.
 *
 * The contract now: the first rejection buys a forced token mint and one retry;
 * only a rejection that survives THAT is treated as a license problem.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';

/* ── Fake WebSocket ───────────────────────────────────────────────────────
   Same shape as mcpTaskBanner.test.tsx: a Proxy no-ops the wide surface the
   provider pokes, while `on()` keeps the real registry the tests emit through.
   The token/connection members are spies because they ARE the contract here. */
type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();

const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const renewToken = vi.fn<(force?: boolean) => Promise<string | null>>();
const connect = vi.fn(() => Promise.resolve());
const disconnect = vi.fn();
const suspendReconnect = vi.fn();
const resumeReconnect = vi.fn();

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
  renewToken,
  retryMcpSetupSilently: () => false,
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
  parkWebSocketService: () => {},
  hasParkedWebSocket: () => false,
  takeParkedWebSocketService: () => false,
}));

/* The provider's mount path pokes REST (conversations, credits, settings);
   none of it matters here, so everything answers with an empty object. */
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

let ctx: ReturnType<typeof useChat> | null = null;

function Probe() {
  ctx = useChat();
  return null;
}

/** Mount the provider and forget its own boot-time connect(), so every later
 *  connect() this suite counts is a RETRY. */
const renderChat = () => {
  const result = render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
      </ChatProvider>
    </LayoutProvider>,
  );
  expect(connect, 'the provider connects once on mount').toHaveBeenCalledTimes(1);
  connect.mockClear();
  return result;
};

/** The persisted "go straight to the license screen on reload" marker. */
const persistedFlag = () => sessionStorage.getItem('ewb-license-invalid');

const authError = (message = 'Invalid or expired token') =>
  act(() => {
    emit('auth_error', { message });
  });

beforeEach(() => {
  handlers.clear();
  ctx = null;
  renewToken.mockReset();
  connect.mockClear();
  disconnect.mockClear();
  suspendReconnect.mockClear();
  resumeReconnect.mockClear();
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

describe('the first rejected handshake', () => {
  it('renews the token and retries instead of claiming the license was removed', async () => {
    renewToken.mockResolvedValue('fresh-token');
    renderChat();

    authError();

    await waitFor(() => expect(connect, 'the handshake is retried').toHaveBeenCalledTimes(1));
    expect(renewToken, 'the cached token may be the same dead one').toHaveBeenCalledWith(true);
    expect(ctx?.licenseInvalid, 'an expired token is NOT a removed license').toBe(false);
    expect(persistedFlag(), 'nothing is persisted that would survive a reload').toBeNull();
  });

  it('drops the dead socket first so the backoff loop cannot race the retry', async () => {
    renewToken.mockResolvedValue('fresh-token');
    renderChat();

    authError();

    await waitFor(() => expect(disconnect).toHaveBeenCalled());
    expect(ctx?.connectionStatus, 'the user sees "reconnecting", not a dead UI').toBe('reconnecting');
  });
});

describe('a rejection that survives the retry', () => {
  it('surfaces the license screen — this really is a revoked key', async () => {
    renewToken.mockResolvedValue('fresh-token');
    renderChat();

    authError();
    await waitFor(() => expect(connect).toHaveBeenCalledTimes(1));

    // The freshly-minted token was rejected too.
    authError('License not found for this site');

    await waitFor(() => expect(ctx?.licenseInvalid).toBe(true));
    expect(persistedFlag(), 'a reload must land straight on the license screen').toBe('1');
    expect(ctx?.connectionStatus).toBe('error');
    expect(ctx?.error).toBe('License not found for this site');
  });

  it('gives up immediately when no token can be minted at all', async () => {
    renewToken.mockResolvedValue(null);
    renderChat();

    authError();

    await waitFor(() => expect(ctx?.licenseInvalid).toBe(true));
    expect(persistedFlag()).toBe('1');
    expect(connect, 'there is nothing to retry with').not.toHaveBeenCalled();
  });
});

describe('the reconnect screen', () => {
  it('stops the retry loop when the license really is the problem', async () => {
    renewToken.mockResolvedValue('fresh-token');
    renderChat();

    authError();
    await waitFor(() => expect(connect).toHaveBeenCalledTimes(1));
    authError('License not found for this site');

    await waitFor(() => expect(ctx?.licenseInvalid).toBe(true));
    /* disconnect() only drops the socket that is open; the close it causes is
       what schedules the next attempt, and each attempt mints a token over
       REST first. Without this the screen issues requests forever. */
    expect(suspendReconnect, 'no more handshakes against a revoked license').toHaveBeenCalled();
  });

  it('makes exactly one healing attempt on a page that opens on it', async () => {
    sessionStorage.setItem('ewb-license-invalid', '1');
    renewToken.mockResolvedValue('fresh-token');

    render(
      <LayoutProvider>
        <ChatProvider>
          <Probe />
        </ChatProvider>
      </LayoutProvider>,
    );

    /* The attempt is worth making — the persisted flag can be stale, and a
       successful auth is the only thing that clears it — but its repeats are
       not, so they are stopped before the first close can schedule one. */
    expect(connect, 'the stale flag still gets its chance to be disproved').toHaveBeenCalledTimes(1);
    await waitFor(() => expect(suspendReconnect).toHaveBeenCalled());
  });

  it('gives the retry loop back once the license answers for itself', async () => {
    sessionStorage.setItem('ewb-license-invalid', '1');
    render(
      <LayoutProvider>
        <ChatProvider>
          <Probe />
        </ChatProvider>
      </LayoutProvider>,
    );

    act(() => {
      emit('connected', {});
    });

    expect(resumeReconnect, 'a dropped socket is just a dropped socket again').toHaveBeenCalled();
  });
});

describe('a tab left open all day', () => {
  it('gets its one-shot recovery back after every successful auth', async () => {
    renewToken.mockResolvedValue('fresh-token');
    renderChat();

    // Morning: token expired, healed.
    authError();
    await waitFor(() => expect(connect).toHaveBeenCalledTimes(1));
    act(() => {
      emit('connected', {});
    });

    // Afternoon: the replacement token has now expired too.
    authError();

    await waitFor(() => expect(connect).toHaveBeenCalledTimes(2));
    expect(ctx?.licenseInvalid, 'the second expiry heals exactly like the first').toBe(false);
    expect(persistedFlag()).toBeNull();
  });
});
