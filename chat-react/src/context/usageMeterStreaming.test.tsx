/**
 * Pins that the context meter moves during a turn, not only after it.
 *
 * The bug (prod, 2026-09-19): the bar is totalInputTokens / contextWindow, and
 * only usage_update — sent once, when the whole turn ends — set totalInputTokens.
 * A 139-step build therefore showed the previous turn's 6% for eighteen minutes
 * while the CLI's context grew to 168k and auto-compacted. usage_streaming
 * already carried the per-message context; the handler only read outputTokens.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render } from '@testing-library/react';

/* ── Fake WebSocket ───────────────────────────────────────────────────────
   Same shape as creditsRefocus.test.tsx: a Proxy no-ops the wide surface the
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

/** End of the first turn: what the bar showed for the whole of the next one. */
const firstTurnEnds = () =>
  emit('usage_update', {
    inputTokens: 2,
    outputTokens: 817,
    cacheCreationTokens: 51626,
    cacheReadTokens: 9931,
    totalCostUsd: 0.35,
    durationMs: 12000,
    durationApiMs: 11000,
    numTurns: 1,
    contextWindow: 1000000,
    maxOutputTokens: 128000,
    model: 'claude-opus-5',
    sessionTotals: { totalInputTokens: 61559, totalOutputTokens: 817, totalCost: 1.04 },
  });

beforeEach(() => {
  handlers.clear();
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

describe('context meter during a long turn', () => {
  it('follows the context each streamed assistant message reports', async () => {
    renderChat();
    await firstTurnEnds();
    expect(ctx?.usage?.sessionTotals.totalInputTokens).toBe(61559);

    await emit('usage_streaming', {
      outputTokens: 40,
      inputTokens: 1,
      cacheCreationTokens: 2518,
      cacheReadTokens: 163999,
    });

    expect(ctx?.usage?.sessionTotals.totalInputTokens, 'input + cache creation + cache read').toBe(166518);
    expect(ctx?.usage?.streamingOutputTokens).toBe(40);
    expect(ctx?.usage?.contextWindow, 'the window only comes from usage_update').toBe(1000000);
    expect(ctx?.usage?.sessionTotals.totalCost, 'cost is untouched mid-turn').toBe(1.04);
  });

  it('drops back after a compaction shrinks the context', async () => {
    renderChat();
    await firstTurnEnds();
    await emit('usage_streaming', { outputTokens: 10, inputTokens: 1, cacheCreationTokens: 0, cacheReadTokens: 166517 });
    await emit('usage_streaming', { outputTokens: 10, inputTokens: 3, cacheCreationTokens: 12000, cacheReadTokens: 63005 });

    expect(ctx?.usage?.sessionTotals.totalInputTokens).toBe(75008);
  });

  it('keeps the last figure when a message carries no input counts', async () => {
    renderChat();
    await firstTurnEnds();

    await emit('usage_streaming', { outputTokens: 5 });

    expect(ctx?.usage?.sessionTotals.totalInputTokens).toBe(61559);
    expect(ctx?.usage?.streamingOutputTokens).toBe(5);
  });

  it('does not invent a usage object before the first usage_update', async () => {
    renderChat();

    await emit('usage_streaming', { outputTokens: 5, inputTokens: 1, cacheCreationTokens: 100, cacheReadTokens: 200 });

    expect(ctx?.usage, 'no context window to divide by yet').toBeNull();
  });
});
