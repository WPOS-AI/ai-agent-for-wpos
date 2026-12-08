/**
 * The "Your previous message wasn't answered" banner: Send again re-sends the
 * unanswered text (the run produced nothing to continue), Dismiss sends
 * nothing, and a steered last message raises no banner at all.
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
  ctx = null;
  sendPrompt.mockClear();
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

describe('unanswered-message banner', () => {
  it('Send again re-sends the unanswered text, not a "continue where you left off" prompt', async () => {
    act(() => { emit('unanswered_message', { message: 'Now add a FAQ section' }); });
    const b = banner();
    expect(b?.onAction).toBeTypeOf('function');
    expect(b?.dismissible).toBe(false);

    await act(async () => { await b!.onAction!(); });

    expect(sendPrompt).toHaveBeenCalledTimes(1);
    const sent = JSON.stringify(sendPrompt.mock.calls[0]);
    expect(sent).toContain('Now add a FAQ section');
    expect(sent).not.toContain('Continue where you left off');
    expect(banner()).toBeUndefined();
    expect(abortRun).not.toHaveBeenCalled();
  });

  it('Dismiss closes the banner and sends nothing', async () => {
    act(() => { emit('unanswered_message', { message: 'Now add a FAQ section' }); });
    await act(async () => { banner()!.onSecondaryAction!(); });

    expect(banner()).toBeUndefined();
    expect(sendPrompt).not.toHaveBeenCalled();
    expect(abortRun).not.toHaveBeenCalled();
  });

  it('shows nothing on its own — no send until the user clicks', () => {
    act(() => { emit('unanswered_message', { message: 'Now add a FAQ section' }); });
    expect(banner()).toBeDefined();
    expect(sendPrompt).not.toHaveBeenCalled();
    expect(abortRun).not.toHaveBeenCalled();
  });
});

describe('unanswered-message banner after the response timeout (ISS-1833)', () => {
  const startAndSend = async (text: string) => {
    await act(async () => { emit('conversation_created', { conversationId: 'convo-A', title: 'Chat A' }); });
    await act(async () => { await ctx!.sendMessage(text); });
  };

  afterEach(() => { vi.useRealTimers(); });

  it('raises the banner when the 120s timeout fires on a never-answered message', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await startAndSend('Change the hero headline');
    await act(async () => { await vi.advanceTimersByTimeAsync(121_000); });

    expect(ctx!.error).toBeFalsy();
    expect(banner()).toBeDefined();
    expect(sendPrompt).toHaveBeenCalledTimes(1);
  });

  it('raises no banner when the user has moved to another chat before the timeout', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await startAndSend('Change the hero headline');
    const json = (body: unknown) => Promise.resolve({
      ok: true, status: 200, headers: { get: () => 'application/json' },
      json: () => Promise.resolve(body), text: () => Promise.resolve(JSON.stringify(body)),
    } as unknown as Response);
    (window as unknown as { wposConfig: Record<string, unknown> }).wposConfig.apiUrl = 'http://api.test/api';
    vi.stubGlobal('fetch', vi.fn((input: RequestInfo | URL) =>
      String(input).includes("/conversations/convo-B")
        ? json({ conversation: { id: 'convo-B', title: 'Chat B' }, messages: [] })
        : json({ conversations: [], hasMore: false, total: 0 })));
    await act(async () => { await ctx!.selectConversation('convo-B'); });
    await vi.waitFor(() => expect(ctx!.currentConversation?.id).toBe('convo-B'));
    await act(async () => { await vi.advanceTimersByTimeAsync(121_000); });

    expect(banner()).toBeUndefined();
  });
});
