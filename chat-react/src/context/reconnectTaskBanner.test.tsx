/**
 * A dropped connection must not read as a finished task. onDisconnect
 * force-clears isProcessing, which used to look exactly like a run settling,
 * so the green "Task completed" banner appeared behind the Reconnecting modal
 * and stayed after the link came back — while the task was still running.
 *
 * Drives the REAL ChatProvider over a fake WebSocket whose connect/disconnect
 * callbacks the test fires by hand.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const connectCbs = new Set<() => void>();
const disconnectCbs = new Set<() => void>();

const emit = (type: string, msg: Record<string, unknown>) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    handlers.get(type)!.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: (fn: () => void) => { connectCbs.add(fn); return () => connectCbs.delete(fn); },
  onFlush: () => () => {},
  onDisconnect: (fn: () => void) => { disconnectCbs.add(fn); return () => disconnectCbs.delete(fn); },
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
import type { StreamEventMessage } from '@/types';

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

const streamEvent = (event: StreamEventMessage['event']) => ({ event });
const terminal = () => ctx?.notifications.find((n) => n.id === 'task-completed');

/** A turn that has run one MCP call and is still going (no `result` yet). */
function startRunningTurn() {
  act(() => {
    emit('stream_event', streamEvent({
      type: 'message_start',
      message: { id: 'assistant-1', role: 'assistant', model: 'test-model' },
    } as StreamEventMessage['event']));
  });
  act(() => {
    emit('tool_use', {
      tool: { id: 'c1', name: 'mcp__wp-mcp__wp_update_page', displayName: '', input: { title: 'Home' }, status: 'running' },
    });
  });
  act(() => {
    emit('tool_result', { toolId: 'c1', tool_name: 'mcp__wp-mcp__wp_update_page', result: '{"success":true}', isError: false });
  });
}

const drop = () => act(() => { disconnectCbs.forEach((f) => f()); });
const reconnect = () => act(() => { connectCbs.forEach((f) => f()); });

beforeEach(() => {
  handlers.clear();
  connectCbs.clear();
  disconnectCbs.clear();
  ctx = null;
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
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a connection drop mid-task', () => {
  it('does not claim "Task completed" while reconnecting', async () => {
    renderChat();
    startRunningTurn();
    drop();

    await waitFor(() => expect(ctx!.connectionStatus).toBe('reconnecting'));
    // Give the settle effect every chance to (wrongly) fire.
    await act(async () => { await new Promise((r) => setTimeout(r, 50)); });
    expect(terminal(), 'outcome is unknown while the link is down').toBeUndefined();
  });

  it('retracts a banner and shows the run as still going once session_resume says so', async () => {
    renderChat();
    startRunningTurn();
    drop();
    reconnect();
    // Simulate the stale state the bug left behind, then the server's truth.
    act(() => { emit('session_resume', { isProcessing: true }); });

    await waitFor(() => expect(ctx!.isProcessing).toBe(true));
    expect(terminal(), 'a still-running task has no terminal banner').toBeUndefined();
  });

  it('still ends the resumed run in its own banner when it really finishes', async () => {
    renderChat();
    startRunningTurn();
    drop();
    reconnect();
    act(() => { emit('session_resume', { isProcessing: true }); });
    await waitFor(() => expect(ctx!.isProcessing).toBe(true));

    act(() => {
      emit('stream_event', streamEvent({ type: 'message_stop' } as StreamEventMessage['event']));
    });
    act(() => { emit('result', { content: 'Done.' }); });

    await waitFor(() => expect(terminal(), 'the real end of the run fires the banner').toBeTruthy(), { timeout: 5000 });
    expect(terminal()!.message).toBe('Task completed');
  });
});
