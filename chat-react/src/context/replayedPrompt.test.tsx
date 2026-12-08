/**
 * A prompt replayed after a dead socket (services/websocket onFlush):
 * - Thinking is restored for the prompt's OWN chat, not whichever is on screen;
 * - the backend's "wasn't answered / Send again" offer is held back while the
 *   replay is in flight (a click would start a third run);
 * - a prompt_duplicate (backend#917: the original was committed) for a turn
 *   that finished clears Thinking and reads the chat back: the saved reply is
 *   shown, or Send again is offered when the newest row is still the prompt;
 * - for a brand-new chat it adopts the conversation the original created and,
 *   while that turn still runs, re-handshakes bound to it.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, render } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const sendPrompt = vi.fn();
const queueReplay = vi.fn();
const flushReplay = vi.fn();
const reconnect = vi.fn(() => Promise.resolve());
const disconnect = vi.fn();
const flushHandlers = new Set<(m: unknown[]) => void>();
const replay = (messages: unknown[]) => flushHandlers.forEach((h) => h(messages));
const abortRun = vi.fn();

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    handlers.get(type)!.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: () => () => {},
  onFlush(fn: (m: unknown[]) => void) { flushHandlers.add(fn); return () => flushHandlers.delete(fn); },
  onDisconnect: () => () => {},
  onError: () => () => {},
  connect: reconnect,
  disconnect,
  queueReplay,
  flushReplay,
  retryMcpSetupSilently: () => false,
  conversationId: null,
  sendPrompt,
  abort: abortRun,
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

beforeEach(() => {
  handlers.clear();
  flushHandlers.clear();
  ctx = null;
  sendPrompt.mockClear();
  queueReplay.mockClear();
  flushReplay.mockClear();
  reconnect.mockClear();
  disconnect.mockClear();
  abortRun.mockClear();
  localStorage.clear();
  sessionStorage.clear();
  vi.stubGlobal('fetch', vi.fn(okJson));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'test-token',
    restUrl: 'http://localhost/wp-json/',
    pluginUrl: 'http://localhost/plugin/',
    siteId: 'site-1',
  };
  render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
      </ChatProvider>
    </LayoutProvider>,
  );
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

const banner = () => ctx!.notifications.find((n) => n.id === 'unanswered-message');
const prompt = (conversationId: string, clientMessageId = 'cm-1') =>
  ({ type: 'prompt', prompt: 'Add a FAQ', conversationId, clientMessageId });

describe('replayed prompt', () => {
  it('marks the prompt\'s own conversation as processing', () => {
    act(() => { emit('conversation_created', { conversationId: 'convo-B', title: 'B' }); });
    act(() => { replay([prompt('convo-A')]); });
    expect(ctx!.isProcessing).toBe(true);
    expect(ctx!.processingConversationId).toBe('convo-A');
  });

  it('holds back unanswered_message while the replay is in flight, and lets it through after', () => {
    act(() => { emit('unanswered_message', { message: 'Add a FAQ' }); });
    expect(banner()).toBeDefined();
    // The replay supersedes a banner that was already up …
    act(() => { replay([prompt('convo-A')]); });
    expect(banner()).toBeUndefined();
    // … and one that arrives right after it.
    act(() => { emit('unanswered_message', { message: 'Add a FAQ' }); });
    expect(banner()).toBeUndefined();
    // Once the replayed turn has an answer, the banner works normally again.
    act(() => { emit('result', { content: 'done', conversationId: 'convo-A' }); });
    act(() => { emit('unanswered_message', { message: 'Something else' }); });
    expect(banner()).toBeDefined();
  });

  it('a duplicate the backend already finished clears Thinking; a running one keeps it', () => {
    act(() => { replay([prompt('convo-A', 'cm-1')]); });
    act(() => { emit('prompt_duplicate', { clientMessageId: 'cm-1', conversationId: 'convo-A', active: true }); });
    expect(ctx!.isProcessing).toBe(true);

    act(() => { replay([prompt('convo-A', 'cm-2')]); });
    act(() => { emit('prompt_duplicate', { clientMessageId: 'cm-2', conversationId: 'convo-A', active: false }); });
    expect(ctx!.isProcessing).toBe(false);
    expect(ctx!.processingConversationId).toBeNull();
  });

  it('ignores a prompt_duplicate for an id it did not replay', () => {
    act(() => { replay([prompt('convo-A', 'cm-1')]); });
    act(() => { emit('prompt_duplicate', { clientMessageId: 'other', conversationId: 'convo-A', active: false }); });
    expect(ctx!.isProcessing).toBe(true);
  });
});

const json = (body: unknown) => Promise.resolve({
  ok: true, status: 200, headers: { get: () => 'application/json' },
  json: () => Promise.resolve(body), text: () => Promise.resolve(JSON.stringify(body)),
} as unknown as Response);
const serveConversation = (rows: unknown[]) => {
  (window as unknown as { wposConfig: Record<string, unknown> }).wposConfig.apiUrl = 'http://api.test/api';
  vi.stubGlobal('fetch', vi.fn((input: RequestInfo | URL) =>
    String(input).includes('/conversations/convo-A')
      ? json({ conversation: { id: 'convo-A', title: 'A' }, messages: rows })
      : json({ conversations: [], hasMore: false, total: 0 })));
};

describe('prompt_duplicate for a finished turn', () => {
  it('offers Send again when the newest saved row is still the prompt', async () => {
    act(() => { emit('conversation_created', { conversationId: 'convo-A', title: 'A' }); });
    serveConversation([{ id: 'u1', role: 'user', content: 'Add a FAQ' }]);
    act(() => { replay([prompt('convo-A', 'cm-1')]); });
    await act(async () => { emit('prompt_duplicate', { clientMessageId: 'cm-1', ran: true, conversationId: 'convo-A', active: false }); });
    await vi.waitFor(() => expect(banner()).toBeDefined());
    expect(ctx!.isProcessing).toBe(false);
  });

  it('shows the saved reply when the turn finished with one', async () => {
    act(() => { emit('conversation_created', { conversationId: 'convo-A', title: 'A' }); });
    serveConversation([{ id: 'u1', role: 'user', content: 'Add a FAQ' }, { id: 'a1', role: 'assistant', content: 'Added the FAQ.' }]);
    act(() => { replay([prompt('convo-A', 'cm-1')]); });
    await act(async () => { emit('prompt_duplicate', { clientMessageId: 'cm-1', ran: true, conversationId: 'convo-A', active: false }); });
    await vi.waitFor(() => expect(ctx!.messages.some((m) => m.id === 'a1' && m.content === 'Added the FAQ.')).toBe(true));
    expect(banner()).toBeUndefined();
  });
});

describe('prompt_duplicate for a brand-new chat', () => {
  it('adopts the conversation the original created and re-attaches while its turn runs', async () => {
    act(() => { replay([{ type: 'prompt', prompt: 'Add a FAQ', clientMessageId: 'cm-new' }]); });
    act(() => { emit('prompt_duplicate', { clientMessageId: 'cm-new', ran: true, conversationId: 'convo-new', active: true }); });
    expect(queueReplay).toHaveBeenCalledWith({ type: 'conversation_created', conversationId: 'convo-new' });
    expect(flushReplay).toHaveBeenCalled();
    expect(disconnect).toHaveBeenCalledTimes(1);
    expect(reconnect).toHaveBeenCalledWith('convo-new');
    expect(ctx!.isProcessing).toBe(true);
  });
});

describe('prompt_duplicate for an existing chat whose turn is running', () => {
  it('re-handshakes bound to that chat so this tab attaches to the live turn', () => {
    act(() => { emit('conversation_created', { conversationId: 'convo-A', title: 'A' }); });
    act(() => { replay([prompt('convo-A', 'cm-1')]); });
    act(() => { emit('prompt_duplicate', { clientMessageId: 'cm-1', ran: true, conversationId: 'convo-A', active: true }); });
    expect(queueReplay).not.toHaveBeenCalled();
    expect(disconnect).toHaveBeenCalledTimes(1);
    expect(reconnect).toHaveBeenCalledWith('convo-A');
    expect(ctx!.isProcessing).toBe(true);
  });

  it('does not clear Thinking for another chat on a finished duplicate', () => {
    act(() => { emit('conversation_created', { conversationId: 'convo-B', title: 'B' }); });
    act(() => { replay([prompt('convo-B', 'cm-b'), prompt('convo-A', 'cm-a')]); });
    expect(ctx!.processingConversationId).toBe('convo-A');
    act(() => { emit('prompt_duplicate', { clientMessageId: 'cm-b', ran: true, conversationId: 'convo-B', active: false }); });
    expect(ctx!.isProcessing).toBe(true);
    expect(ctx!.processingConversationId).toBe('convo-A');
  });
});
