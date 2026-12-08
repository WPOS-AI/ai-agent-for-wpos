/**
 * "Compact conversation" (Settings → Context window).
 *
 * Clicking Compact used to send "/compact" like a typed message; the backend
 * wrapped it in context notes and the agent replied that it can't run slash
 * commands. Pins the UI half of the fix: the click sends the bare runtime
 * command, adds no chat bubble, shows "Compacting…" then
 * "Conversation compacted · 455k → 38k tokens", moves the context meter, and
 * reports failures in one short line.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const sendPrompt = vi.fn();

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
  sendSteer: vi.fn(),
  abort: vi.fn(),
  setModel: vi.fn(),
  setRuntimeSelection: vi.fn(() => true),
  getRuntimeSelection: vi.fn(),
  cancelQueuedSteers: vi.fn(() => []),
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
import { compactOutcome, formatTokenCount } from '@/utils/compaction';
import type { StreamEventMessage } from '@/types';
import { REST_NS_V1 } from '../constants/legacyProtocol';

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

const prompts = () => sendPrompt.mock.calls.map((c) => c[0] as string);
const compactStrip = () => ctx!.notifications.find((n) => n.id === 'compacting');
const compactError = () => ctx!.notifications.find((n) => n.id === 'compact-error');

/** A finished first turn in conversation conv-1 at 455k / 1M context. */
async function finishedTurn() {
  act(() => emit('connected'));
  await act(async () => { await ctx!.sendMessage('Build me a page'); });
  act(() => emit('conversation_created', { conversationId: 'conv-1' }));
  act(() => emit('stream_event', { event: { type: 'message_start', message: { id: 'a1', role: 'assistant', model: 'm' } } as StreamEventMessage['event'] }));
  act(() => emit('stream_event', { event: { type: 'message_stop' } as StreamEventMessage['event'] }));
  act(() => emit('result', { content: 'Done.' }));
  act(() => emit('usage_update', {
    inputTokens: 1, outputTokens: 1, cacheCreationTokens: 0, cacheReadTokens: 0,
    sessionTotals: { totalInputTokens: 455_000, totalOutputTokens: 9_000, totalCostUsd: 0 },
    contextWindow: 1_000_000, maxOutputTokens: 64_000, model: 'm',
  }));
  sendPrompt.mockClear();
}

beforeEach(() => {
  handlers.clear();
  ctx = null;
  sendPrompt.mockClear();
  localStorage.clear();
  vi.stubGlobal('fetch', vi.fn(okJson));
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

describe('compact conversation', () => {
  it('compacts without a chat bubble and reports 455k → 38k', async () => {
    renderChat();
    await finishedTurn();
    const before = ctx!.messages.length;
    const lastReplyStats = JSON.stringify(ctx!.messages[before - 1]?.metadata?.stats ?? null);

    act(() => ctx!.compactConversation());
    expect(prompts()).toEqual(['/compact']);
    expect(ctx!.messages).toHaveLength(before); // no "/compact" user bubble
    expect(ctx!.isCompacting).toBe(true);
    expect(compactStrip()?.message).toBe('Compacting conversation…');

    // The runtime's own "compaction ended" can precede the outcome: keep spinning.
    act(() => emit('compacting', { active: false }));
    expect(ctx!.isCompacting).toBe(true);

    act(() => emit('compact_result', { ok: true, trigger: 'manual', preTokens: 455_000, postTokens: 38_000 }));
    act(() => emit('result', { content: '', duration_ms: 12_000 }));

    expect(ctx!.isCompacting).toBe(false);
    expect(compactStrip()).toMatchObject({ type: 'success', message: 'Conversation compacted · 455k → 38k tokens' });
    expect(ctx!.usage?.sessionTotals.totalInputTokens).toBe(38_000); // context meter moves
    expect(ctx!.messages).toHaveLength(before); // and no assistant reply
    // The compaction's result does not restamp the last reply's stats.
    expect(JSON.stringify(ctx!.messages[before - 1]?.metadata?.stats ?? null)).toBe(lastReplyStats);
  });

  it('shows a short error when compaction fails', async () => {
    renderChat();
    await finishedTurn();
    act(() => ctx!.compactConversation());
    act(() => emit('compact_result', { ok: false, message: "Couldn't compact this conversation. Please try again." }));
    act(() => emit('result', { content: '' }));

    expect(ctx!.isCompacting).toBe(false);
    expect(compactError()).toMatchObject({ type: 'error', message: "Couldn't compact this conversation. Please try again." });
    expect(compactStrip()).toBeUndefined(); // never a green "compacted"
    expect(ctx!.usage?.sessionTotals.totalInputTokens).toBe(455_000);
  });

  it('does not send anything when there is nothing to compact', async () => {
    renderChat();
    act(() => emit('connected'));
    act(() => ctx!.compactConversation());
    expect(prompts()).toEqual([]);
    expect(ctx!.isCompacting).toBe(false);
    expect(compactError()?.message).toBe('Nothing to compact yet.');
  });
});

describe('compactOutcome', () => {
  it('formats token counts and tolerates a runtime without them', () => {
    expect(formatTokenCount(455_000)).toBe('455k');
    expect(formatTokenCount(1_200_000)).toBe('1.2M');
    expect(compactOutcome({ type: 'compact_result', ok: true, preTokens: null, postTokens: null }))
      .toEqual({ ok: true, summary: 'Conversation compacted', postTokens: null });
    expect(compactOutcome({ type: 'compact_result', ok: false })).toMatchObject({ ok: false });
  });
});
