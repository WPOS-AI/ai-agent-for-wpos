/**
 * Two things that used to need a page refresh.
 *
 *   - A chat's new title. The sidebar row is created as "New Chat" before the
 *     backend titles it, and the title push only triggered a list reload — a
 *     reload that was permanently skipped once its retry cap had been hit. The
 *     pushed title is now applied to the list directly.
 *   - The chat restored after a reload. The restore gave up after 3 quick
 *     tries (~9s) but left the saved id behind, and ChatArea keeps the chat
 *     invisible while a restore is pending — so a slow or restarting dev
 *     backend left it blank until a refresh. It now keeps retrying while that
 *     chat is still the one to restore, and again when the socket reconnects.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, render, waitFor } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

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
  connect: () => Promise.resolve(),
  retryMcpSetupSilently: () => false,
  conversationId: null,
  sendPrompt: vi.fn(),
  sendSteer: vi.fn(),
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

const json = (body: unknown, status = 200) =>
  Promise.resolve({
    ok: status >= 200 && status < 300,
    status,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  } as unknown as Response);

/** Routes the backend REST calls this file cares about; everything else is {}. */
let route: (url: string) => Promise<Response> | null = () => null;
const emptyList = () => json({ conversations: [], hasMore: false, total: 0 });
const fetchMock = vi.fn((input: RequestInfo | URL) => {
  const url = String(input);
  return route(url) ?? (/\/conversations(\?|$)/.test(url) ? emptyList() : json({}));
});

const convo = (id: string, title: string) => ({
  id, title, created_at: '2026-09-21T00:00:00Z', updated_at: '2026-09-21T00:00:00Z',
});

beforeEach(() => {
  handlers.clear();
  ctx = null;
  route = () => null;
  fetchMock.mockClear();
  localStorage.clear();
  sessionStorage.clear();
  vi.stubGlobal('fetch', fetchMock);
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    apiUrl: 'http://api.test/api',
    token: 'test-token',
    restUrl: 'http://localhost/wp-json/',
    pluginUrl: 'http://localhost/plugin/',
    siteId: 'site-1',
  };
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a title the backend pushes', () => {
  it('shows in the sidebar straight away, even when the list reload fails', async () => {
    let listFails = false;
    route = (url) => (/\/conversations(\?|$)/.test(url)
      ? (listFails ? json({ error: 'down' }, 500) : json({ conversations: [convo('c1', 'New Chat')], hasMore: false, total: 1 }))
      : null);

    renderChat();
    await waitFor(() => expect(ctx!.conversations.map((c) => c.title)).toEqual(['New Chat']));

    listFails = true;
    act(() => { emit('conversation_title_updated', { conversationId: 'c1', title: 'Mouse kit page' }); });

    await waitFor(() => expect(ctx!.conversations.map((c) => c.title)).toEqual(['Mouse kit page']));
  });
});

describe('the chat restored after a reload', () => {
  const saved = JSON.stringify({ id: 'c1', title: 'Mouse kit page' });
  const loaded = () => json({ conversation: convo('c1', 'Mouse kit page'), messages: [
    { id: 'm1', role: 'user', content: 'Build the mouse kit page', created_at: '2026-09-21T00:00:00Z' },
  ] });

  it('keeps retrying past the old 3-try cap until the backend answers', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    sessionStorage.setItem('wpchat_active_conversation', saved);
    let calls = 0;
    route = (url) => {
      if (!/\/conversations\/c1$/.test(url)) return null;
      calls += 1;
      return calls <= 5 ? json({ error: 'restarting' }, 502) : loaded();
    };

    renderChat();
    // 1.5s + 3s + 4.5s + 6s + 7.5s of backoff before the 6th attempt.
    await act(async () => { await vi.advanceTimersByTimeAsync(25_000); });

    await waitFor(() => expect(ctx!.currentConversation?.id).toBe('c1'));
    expect(ctx!.messages.map((m) => m.content)).toEqual(['Build the mouse kit page']);
    expect(calls).toBe(6);
  });

  it('retries when the socket reconnects', async () => {
    sessionStorage.setItem('wpchat_active_conversation', saved);
    let backendUp = false;
    route = (url) => (/\/conversations\/c1$/.test(url)
      ? (backendUp ? loaded() : json({ error: 'down' }, 502))
      : null);

    renderChat();
    await waitFor(() => expect(fetchMock.mock.calls.some((c) => /\/conversations\/c1$/.test(String(c[0])))).toBe(true));
    expect(ctx!.currentConversation).toBeNull();

    backendUp = true;
    act(() => { emit('connected'); });

    await waitFor(() => expect(ctx!.currentConversation?.id).toBe('c1'));
  });

  it('stops retrying once the user has moved on to another chat', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    sessionStorage.setItem('wpchat_active_conversation', saved);
    let calls = 0;
    route = (url) => {
      if (!/\/conversations\/c1$/.test(url)) return null;
      calls += 1;
      return json({ error: 'down' }, 502);
    };

    renderChat();
    await waitFor(() => expect(calls).toBeGreaterThanOrEqual(1));
    act(() => { ctx!.startNewChat(); });
    const callsWhenLeft = calls;
    await act(async () => { await vi.advanceTimersByTimeAsync(60_000); });

    // At most the one retry already scheduled before the switch — then nothing.
    expect(calls - callsWhenLeft).toBeLessThanOrEqual(1);
  });
});
