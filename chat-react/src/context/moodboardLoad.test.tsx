/**
 * Pins how the Branding kit gets the site's saved moodboard.
 *
 * The backend rejects anything sent between socket open and its 'connected'
 * ack ("Not authenticated"), so the request waits for the ack — on a reconnect
 * too — and a saved copy never replaces a live board from the agent.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render } from '@testing-library/react';

/* ── Fake WebSocket ───────────────────────────────────────────────────────
   Same shape as creditsRefocus.test.tsx: a Proxy no-ops the wide surface the
   provider pokes, while `on()` keeps the real registry the tests emit through. */
type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const disconnectHandlers = new Set<() => void>();
let sent: Record<string, unknown>[] = [];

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
  onDisconnect(fn: () => void) {
    disconnectHandlers.add(fn);
    return () => disconnectHandlers.delete(fn);
  },
  send(msg: Record<string, unknown>) {
    sent.push(msg);
    return true;
  },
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
import { LayoutProvider, useLayout } from '@/context/LayoutContext';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const jsonResponse = (body: Record<string, unknown>) =>
  ({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  }) as unknown as Response;

let ctx: ReturnType<typeof useChat> | null = null;
let layout: ReturnType<typeof useLayout> | null = null;

function Probe() {
  ctx = useChat();
  layout = useLayout();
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

const board = (name: string) => ({
  name,
  tone: 'bold',
  entries: [{ id: 'entry_001', type: 'palette', data: { colors: ['#141B24'] }, created_at: '' }],
});
const moodboardRequests = () => sent.filter((m) => m.type === 'get_moodboards' || m.type === 'load_moodboard');

beforeEach(() => {
  handlers.clear();
  disconnectHandlers.clear();
  sent = [];
  ctx = null;
  vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(jsonResponse({}))));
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

describe('saved moodboard', () => {
  it('asks only after the server ack, then loads the newest board', async () => {
    renderChat();
    act(() => ctx!.requestLatestMoodboard());
    expect(moodboardRequests()).toEqual([]);

    await emit('connected', {});
    expect(moodboardRequests()).toEqual([{ type: 'get_moodboards' }]);

    await emit('moodboards_list', { moodboards: [{ name: 'primekit-2026' }, { name: 'older' }] });
    expect(moodboardRequests()[moodboardRequests().length - 1]).toEqual({ type: 'load_moodboard', name: 'primekit-2026' });

    await emit('moodboard_update', { moodboard: board('primekit-2026') });
    expect(ctx!.moodboard?.name).toBe('primekit-2026');

    // Loaded: neither another ack nor another request asks again.
    await emit('connected', {});
    act(() => ctx!.requestLatestMoodboard());
    expect(moodboardRequests()).toHaveLength(2);
  });

  it('retries on the next ack after a reconnect lost the reply', async () => {
    renderChat();
    await emit('connected', {});
    act(() => ctx!.requestLatestMoodboard());
    expect(moodboardRequests()).toHaveLength(1);
    act(() => disconnectHandlers.forEach((fn) => fn()));
    await emit('connected', {});
    expect(moodboardRequests()).toEqual([{ type: 'get_moodboards' }, { type: 'get_moodboards' }]);
  });

  it('never loads a saved copy over a live board, and ignores lists it did not ask for', async () => {
    renderChat();
    await emit('moodboards_list', { moodboards: [{ name: 'x' }] });
    expect(moodboardRequests()).toEqual([]);

    await emit('connected', {});
    act(() => ctx!.requestLatestMoodboard());
    // Same tick, no render between them: the ref must already hold the live board.
    act(() => {
      handlers.get('moodboard_update')?.forEach((h) => h({ type: 'moodboard_update', moodboard: board('live') }));
      handlers.get('moodboards_list')?.forEach((h) => h({ type: 'moodboards_list', moodboards: [{ name: 'saved' }] }));
    });
    expect(moodboardRequests()).toEqual([{ type: 'get_moodboards' }]);
    expect(ctx!.moodboard?.name).toBe('live');
  });

  it('drops the saved copy when a live board arrived while it was loading', async () => {
    renderChat();
    await emit('connected', {});
    act(() => ctx!.requestLatestMoodboard());
    await emit('moodboards_list', { moodboards: [{ name: 'saved' }] });
    expect(moodboardRequests()[moodboardRequests().length - 1]).toEqual({ type: 'load_moodboard', name: 'saved' });
    await emit('moodboard_update', { moodboard: board('live') });
    await emit('moodboard_update', { moodboard: board('saved'), requested: true });
    expect(ctx!.moodboard?.name).toBe('live');
  });

  it('shows the saved copy when nothing live arrived first', async () => {
    renderChat();
    await emit('connected', {});
    act(() => ctx!.requestLatestMoodboard());
    await emit('moodboards_list', { moodboards: [{ name: 'saved' }] });
    await emit('moodboard_update', { moodboard: board('saved'), requested: true });
    expect(ctx!.moodboard?.name).toBe('saved');
  });

  it('moodboard_open opens the Design System and brings the Moodboard tab forward', async () => {
    renderChat();
    const before = ctx!.moodboardOpenNonce;
    await emit('moodboard_open', { name: 'live' });
    expect(ctx!.moodboardOpenNonce).toBe(before + 1);
    expect(layout!.activeRightPanel).toBe('design-system');
  });
});
