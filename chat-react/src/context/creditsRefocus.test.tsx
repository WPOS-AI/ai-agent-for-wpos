/**
 * Pins what a tab switch is allowed to do to the credits readout.
 *
 * The bug (QA, Chrome): 1,000 credits, send "Hi", the socket reports 980, switch
 * to another Chrome tab, switch back — 1,000 again, and the Command Center now
 * disagrees with the workspace. The refocus poll reads /license-info, WordPress
 * serves that from a five-minute transient, and the pre-spend figure it handed
 * back was HIGHER than the live one — which the old guard read as "a top-up
 * landed" and applied, putting the spent credits back on screen.
 *
 * The contract now: the refocus read bypasses that cache (`fresh=1`), is applied
 * in EITHER direction because an uncached read is authoritative, and still loses
 * to the socket whenever a credits event beats it home.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';

/* ── Fake WebSocket ───────────────────────────────────────────────────────
   Same shape as licenseReconnect.test.tsx: a Proxy no-ops the wide surface the
   provider pokes, while `on()` keeps the real registry the tests emit through. */
type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();

const emit = (type: string, msg: Record<string, unknown> = {}) =>
  act(() => {
    handlers.get(type)?.forEach((h) => h({ type, ...msg }));
  });

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    const set = handlers.get(type) as Set<Handler>;
    set.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: () => () => {},
  onFlush: () => () => {},
  onDisconnect: () => () => {},
  onError: () => () => {},
  connect: () => Promise.resolve(),
  disconnect: () => {},
  renewToken: () => Promise.resolve(null),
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

import { ChatProvider, useChat } from '@/context/ChatContext';
import { LayoutProvider } from '@/context/LayoutContext';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const jsonResponse = (body: Record<string, unknown>) =>
  ({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as unknown as Response;

/** What the five-minute transient still holds: the balance before the turn. */
const STALE = { plan: 'pro', credits: { balance: 1000 } };

/** Every uncached /license-info URL the provider asked for, in order. */
let freshReads: string[] = [];
/** What an uncached read answers. A test that cares about timing hands back a
 *  promise it resolves itself. */
let answerFresh: () => Promise<Response> = () => Promise.resolve(jsonResponse(STALE));

const fetchMock = vi.fn((input: RequestInfo | URL) => {
  const url = String(input);
  if (url.includes('/license-info')) {
    if (url.includes('fresh=1')) {
      freshReads.push(url);
      return answerFresh();
    }
    // The mount seed. WordPress answers this one from the transient.
    return Promise.resolve(jsonResponse(STALE));
  }
  return Promise.resolve(jsonResponse({}));
});

let ctx: ReturnType<typeof useChat> | null = null;

function Probe() {
  ctx = useChat();
  return null;
}

const renderChat = () =>
  render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
      </ChatProvider>
    </LayoutProvider>,
  );

/** A turn: the socket reports the spend the moment it happens. */
const spend = (newBalance: number, creditsUsed = 20) =>
  emit('credits_deducted', { newBalance, creditsUsed, costSoFar: creditsUsed });

/** Alt-tab back. Chrome fires both of these for one switch. */
const returnToTab = () =>
  act(() => {
    window.dispatchEvent(new Event('focus'));
    document.dispatchEvent(new Event('visibilitychange'));
  });

beforeEach(() => {
  handlers.clear();
  ctx = null;
  freshReads = [];
  answerFresh = () => Promise.resolve(jsonResponse(STALE));
  fetchMock.mockClear();
  vi.stubGlobal('fetch', fetchMock);
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'test-token',
    restUrl: `http://localhost/wp-json/${REST_NS_V1}`,
    pluginUrl: 'http://localhost/plugin/',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('coming back to the Command Center tab after a turn', () => {
  it('reads past the cache, so the spent credits stay spent', async () => {
    answerFresh = () => Promise.resolve(jsonResponse({ plan: 'pro', credits: { balance: 980 } }));
    renderChat();
    await emit('credits_info', { balance: 1000, plan: 'pro' });
    await spend(980);
    expect(ctx?.credits?.credits, 'the socket reported the spend').toBe(980);

    returnToTab();

    await waitFor(() => expect(freshReads).toHaveLength(1));
    expect(freshReads[0], 'a cached read is what handed the credits back').toContain('fresh=1');
    await waitFor(() => expect(ctx?.credits?.credits).toBe(980));
  });

  it('applies a lower balance the socket never saw', async () => {
    // Spent elsewhere — another site on the same account, or the workspace UI.
    // The old "only a higher figure can be real" guard dropped exactly this.
    answerFresh = () => Promise.resolve(jsonResponse({ plan: 'pro', credits: { balance: 640 } }));
    renderChat();
    await emit('credits_info', { balance: 1000, plan: 'pro' });

    returnToTab();

    await waitFor(() => expect(ctx?.credits?.credits).toBe(640));
  });

  it('still takes a top-up bought on the billing site', async () => {
    answerFresh = () =>
      Promise.resolve(jsonResponse({ plan: 'pro', credits: { balance: 5000, creditsIncluded: 5000 } }));
    renderChat();
    await emit('credits_info', { balance: 20, plan: 'pro' });

    returnToTab();

    await waitFor(() => expect(ctx?.credits?.credits).toBe(5000));
    expect(ctx?.credits?.total, 'the allowance is REST-only — the socket never sends it').toBe(5000);
  });

  it('asks once per switch, not once per event Chrome fires', async () => {
    renderChat();
    await emit('credits_info', { balance: 1000, plan: 'pro' });

    returnToTab();
    returnToTab();

    await waitFor(() => expect(freshReads).toHaveLength(1));
    // The read is uncached and reaches the backend, so flicking between tabs
    // must not turn into a request per flick.
    expect(freshReads, 'rate-limited to one read per window').toHaveLength(1);
  });

  it('loses to a credits event that lands while it is in flight', async () => {
    let release: ((r: Response) => void) | null = null;
    answerFresh = () => new Promise<Response>((resolve) => { release = resolve; });
    renderChat();
    await emit('credits_info', { balance: 1000, plan: 'pro' });

    returnToTab();
    await waitFor(() => expect(freshReads).toHaveLength(1));

    // The next turn settles before the read comes back.
    await spend(960, 40);
    await act(async () => {
      release?.(jsonResponse({ plan: 'pro', credits: { balance: 1000 } }));
      await Promise.resolve();
    });

    expect(ctx?.credits?.credits, 'the socket is never stale; it wins').toBe(960);
  });
});
