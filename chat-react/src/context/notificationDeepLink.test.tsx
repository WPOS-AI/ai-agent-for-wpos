/**
 * Clicking a "your task is done" OS notification opens the conversation the
 * task ran in.
 *
 * Before, the notification carried no payload and had no click handler, so a
 * click on the Windows toast dismissed it and went nowhere. These tests drive
 * the REAL ChatProvider over a fake WebSocket, finish a run while the tab is
 * hidden, click the toast, and check the conversation it opens.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, waitFor } from '@testing-library/react';

/* ── Fake WebSocket (same shape as the other provider suites) ───────────── */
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
};
const fakeWs = new Proxy(base, {
  get(target, prop) {
    if (prop in target) return target[prop as string];
    return () => undefined;
  },
});
/* Moving to another chat while A runs parks A's socket; its completion arrives
   through the signal callback the provider hands to parkWebSocketService. */
let parkedSignal: ((kind: 'question' | 'done' | 'running', id: string) => void) | null = null;
vi.mock('@/services/websocket', () => ({
  WebSocketService: class {},
  getWebSocketService: () => fakeWs,
  destroyWebSocketService: () => {},
  parkWebSocketService: (_id: string | null, cb?: (kind: 'question' | 'done' | 'running', id: string) => void) => { parkedSignal = cb ?? null; },
  hasParkedWebSocket: () => false,
  takeParkedWebSocketService: () => false,
}));

import { ChatProvider, useChat } from '@/context/ChatContext';
import { LayoutProvider } from '@/context/LayoutContext';
import { clearBrowserTabStatus } from '@/utils/browserTabStatus';

/* ── REST: a conversation fetch returns that conversation; the rest is {} ── */
const json = (body: unknown) => Promise.resolve({
  ok: true,
  status: 200,
  headers: { get: () => 'application/json' },
  json: () => Promise.resolve(body),
  text: () => Promise.resolve(JSON.stringify(body)),
} as unknown as Response);

const fetchMock = vi.fn((input: RequestInfo | URL) => {
  const url = String(input);
  const m = url.match(/\/conversations\/(convo-[A-Z])(?:\?|$)/);
  if (m) return json({ conversation: { id: m[1], title: `Chat ${m[1]}` }, messages: [] });
  if (/\/conversations(\?|$)/.test(url)) return json({ conversations: [], hasMore: false, total: 0 });
  return json({});
});
const conversationLoads = () =>
  fetchMock.mock.calls.map(([u]) => String(u)).filter((u) => /\/conversations\/convo-/.test(u));

/* ── OS notifications ───────────────────────────────────────────────────── */
class FakeNotification {
  static permission: NotificationPermission = 'granted';
  onclick: ((e: { preventDefault: () => void }) => void) | null = null;
  close = vi.fn();
  constructor(public title: string, public options: NotificationOptions) { shown.push(this); }
}
let shown: FakeNotification[] = [];
const doneToast = () => shown.find((n) => n.title === 'WPOS');

let hidden = false;
let ctx: ReturnType<typeof useChat> | null = null;
function Probe() { ctx = useChat(); return null; }

const renderChat = () => render(
  <LayoutProvider><ChatProvider><Probe /></ChatProvider></LayoutProvider>,
);

beforeEach(() => {
  handlers.clear();
  shown = [];
  hidden = false;
  fetchMock.mockClear();
  vi.stubGlobal('fetch', fetchMock);
  vi.stubGlobal('Notification', FakeNotification);
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
  vi.spyOn(window, 'focus').mockImplementation(() => {});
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
  clearBrowserTabStatus();
  cleanup();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  delete (window as unknown as Record<string, unknown>).wposConfig;
  ctx = null;
});

/** A run starts in conversation A: the backend announces it, which points
 *  both the running and the viewed conversation at A. */
async function startRunIn(id: string) {
  await act(async () => { emit('conversation_created', { conversationId: id, title: `Chat ${id}` }); });
}

describe('notification deep link', () => {
  it('marks a failed response with an error and clears it when retrying', async () => {
    renderChat();
    await startRunIn('convo-A');
    const originalTitle = document.title;
    hidden = true;
    await act(async () => { emit('error', { message: "We couldn't resume this conversation" }); });
    expect(ctx!.conversationAttention['convo-A']).toBe('error');
    expect(document.title).toBe('Error · WPOS');
    expect(document.querySelector('link[rel="icon"]')?.getAttribute('href')).toContain('data:image/svg+xml,');
    hidden = false;
    act(() => { document.dispatchEvent(new Event('visibilitychange')); });
    expect(document.title).toBe(originalTitle);
    expect(ctx!.conversationAttention['convo-A']).toBe('error');
    await act(async () => { emit('result', { content: '' }); });
    expect(ctx!.conversationAttention['convo-A']).toBe('error');
    await act(async () => { await ctx!.sendMessage('Try again'); });
    expect(ctx!.conversationAttention['convo-A']).toBeUndefined();
  });

  it('opens the conversation a background run finished in', async () => {
    renderChat();
    await startRunIn('convo-A');

    /* The user moves to another chat while A keeps working. */
    await act(async () => { await ctx!.selectConversation('convo-B'); });
    await waitFor(() => expect(ctx!.currentConversation?.id).toBe('convo-B'));

    /* A finishes while the tab is in the background. */
    hidden = true;
    await act(async () => { parkedSignal?.('done', 'convo-A'); });

    const toast = doneToast();
    expect(toast, 'a finished run raises the toast').toBeTruthy();
    expect(toast!.options.data).toEqual({ conversationId: 'convo-A' });
    /* The toast always reads "task complete", even for a run that finished in
       a conversation that is not on screen. */
    expect(toast!.options.body).toBe('Your task is complete!');

    fetchMock.mockClear();
    await act(async () => { toast!.onclick!({ preventDefault: () => {} }); });

    expect(window.focus).toHaveBeenCalled();
    expect(toast!.close).toHaveBeenCalled();
    await waitFor(() => expect(ctx!.currentConversation?.id).toBe('convo-A'));
    expect(conversationLoads().some((u) => u.includes('/conversations/convo-A'))).toBe(true);
  });

  it('only focuses when the finished run is already the one on screen', async () => {
    renderChat();
    await startRunIn('convo-A');

    hidden = true;
    await act(async () => { emit('result', {}); });

    const toast = doneToast()!;
    expect(toast.options.data).toEqual({ conversationId: 'convo-A' });
    /* Existing behaviour, unchanged for the conversation on screen. */
    expect(toast.options).toMatchObject({
      body: 'Your task is complete!',
      tag: 'wpos-done',
      silent: true,
    });

    fetchMock.mockClear();
    await act(async () => { toast.onclick!({ preventDefault: () => {} }); });

    expect(window.focus).toHaveBeenCalled();
    expect(toast.close).toHaveBeenCalled();
    /* Nothing to switch to, so no reload of the chat being looked at. */
    expect(conversationLoads()).toHaveLength(0);
    expect(ctx!.currentConversation?.id).toBe('convo-A');
  });

  it('says it needs input when the run on screen stopped to ask a question', async () => {
    renderChat();
    await startRunIn('convo-A');
    const stream = (event: Record<string, unknown>) => act(async () => { emit('stream_event', { event }); });
    await stream({ type: 'message_start', message: { id: 'a1', role: 'assistant', model: 'm' } });
    await stream({ type: 'content_block_start', index: 0, content_block: { type: 'text', text: '' } });
    await stream({
      type: 'content_block_delta', index: 0,
      delta: { type: 'text_delta', text: '```ask\n{"questions":[{"question":"What are your brand colors?","options":["A","B"]}]}\n```' },
    });
    await stream({ type: 'message_stop' });

    hidden = true;
    await act(async () => { emit('result', {}); });

    expect(doneToast()!.options.body).toBe('WPOS needs your input to continue.');
  });

  it('raises nothing while the tab is visible, as before', async () => {
    renderChat();
    await startRunIn('convo-A');
    await act(async () => { emit('result', {}); });
    expect(doneToast()).toBeUndefined();
  });
});
