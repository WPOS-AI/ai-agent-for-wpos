/**
 * A page reload continues the same chat and the same running turn.
 *
 * The flow: give the agent a task, let it work, reload, ask "what are you
 * doing?". The backend reattaches the socket to the live agent and sends
 * session_resume; these pin the browser half:
 *
 *   - the open chat survives a new tab / reopened browser (localStorage), so the
 *     next message continues the conversation instead of starting a new one;
 *   - session_resume rebuilds the running turn — text, tools, the task list —
 *     into the partial row the REST load already painted, not a second copy;
 *   - a chat dragged from the sidebar rides the next message as context.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, render, waitFor } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const sendPrompt = vi.fn();
const sendSteer = vi.fn();
const abortRun = vi.fn();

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
  sendPrompt,
  sendSteer,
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

const renderChat = () =>
  render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
      </ChatProvider>
    </LayoutProvider>,
  );

beforeEach(() => {
  handlers.clear();
  ctx = null;
  sendPrompt.mockClear();
  sendSteer.mockClear();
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
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

const TODOS = [
  { content: 'Build the hero', status: 'completed', activeForm: 'Building the hero' },
  { content: 'Build the pricing table', status: 'in_progress', activeForm: 'Building the pricing table' },
];

const resumeFrame = {
  isProcessing: true,
  isCompacting: false,
  accumulatedText: 'Hero is done. Now building the pricing table',
  agentId: 'general',
  conversationId: 'conv_live',
  messageId: 'msg_live',
  tools: [
    { id: 'tool_read', name: 'Read', status: 'success', input: { file_path: 'widget.json' } },
    { id: 'tool_todo', name: 'TodoWrite', status: 'success', input: { todos: TODOS } },
  ],
  todos: TODOS,
  startedAt: Date.now() - 30_000,
};

describe('the open chat survives a reload', () => {
  it('is remembered beyond the tab, so a new tab continues it', async () => {
    renderChat();
    act(() => { emit('conversation_created', { conversationId: 'conv_kit', title: 'Mouse kit page' }); });

    expect(JSON.parse(sessionStorage.getItem('wpchat_active_conversation') || 'null')?.id).toBe('conv_kit');
    // A new tab has an empty sessionStorage; this is what it falls back to.
    expect(JSON.parse(localStorage.getItem('wpchat_active_conversation:site-1') || 'null')?.id).toBe('conv_kit');
  });
});

describe('a turn still running when the page reloaded', () => {
  it('re-attaches without aborting the run', async () => {
    renderChat();
    act(() => { emit('session_resume', resumeFrame); });
    await waitFor(() => expect(ctx!.isProcessing).toBe(true));
    expect(abortRun).not.toHaveBeenCalled();
    expect(ctx!.notifications.find((n) => n.id === 'resume-confirm')).toBeUndefined();
  });

  it('rebuilds the reply with the tools already run and the task list', async () => {
    renderChat();
    act(() => { emit('session_resume', resumeFrame); });

    await waitFor(() => expect(ctx!.messages.some((m) => m.id === 'msg_live')).toBe(true));
    const bubble = ctx!.messages.find((m) => m.id === 'msg_live')!;
    expect(bubble.content).toBe('Hero is done. Now building the pricing table');
    expect(bubble.tools?.map((t) => t.name)).toEqual(['Read', 'TodoWrite']);
    expect((bubble.tools?.[1]?.input as { todos?: unknown[] })?.todos).toHaveLength(2);
  });

  it('merges into the row instead of painting a second copy, however often it is applied', async () => {
    renderChat();
    act(() => { emit('session_resume', resumeFrame); });
    act(() => { emit('session_resume', resumeFrame); });

    await waitFor(() => expect(ctx!.messages.filter((m) => m.id === 'msg_live')).toHaveLength(1));
    expect(ctx!.messages.filter((m) => m.role === 'assistant')).toHaveLength(1);
  });
});

describe('a chat dragged from the sidebar into the composer', () => {
  it('rides the next message as context, then clears', async () => {
    renderChat();
    act(() => { ctx!.attachConversationRef({ id: 'conv_old', title: 'Homepage hero' }); });
    expect(ctx!.referencedConversations).toEqual([{ id: 'conv_old', title: 'Homepage hero' }]);

    await act(async () => { await ctx!.sendMessage('Use the same colours as that chat'); });

    const call = sendPrompt.mock.calls[0];
    expect(call[0]).toBe('Use the same colours as that chat');
    expect(call[3]).toEqual(['conv_old']);
    const userMsg = ctx!.messages.find((m) => m.role === 'user');
    expect(userMsg?.conversationRefs).toEqual([{ id: 'conv_old', title: 'Homepage hero' }]);
    expect(ctx!.referencedConversations).toEqual([]);
  });

  it('is de-duplicated and capped at three', () => {
    renderChat();
    act(() => {
      ctx!.attachConversationRef({ id: 'conv_1', title: 'One' });
      ctx!.attachConversationRef({ id: 'conv_1', title: 'One again' });
      ctx!.attachConversationRef({ id: 'conv_2', title: 'Two' });
      ctx!.attachConversationRef({ id: 'conv_3', title: 'Three' });
      ctx!.attachConversationRef({ id: 'conv_4', title: 'Four' });
    });
    expect(ctx!.referencedConversations.map((r) => r.id)).toEqual(['conv_1', 'conv_2', 'conv_3']);
  });

  it('sends no references when none were dragged', async () => {
    renderChat();
    await act(async () => { await ctx!.sendMessage('hello'); });
    expect(sendPrompt.mock.calls[0][3]).toBeUndefined();
  });
});
