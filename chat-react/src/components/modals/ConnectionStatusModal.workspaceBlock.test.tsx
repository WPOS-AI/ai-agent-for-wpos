/**
 * "Reconnecting…" / "Can't reach the server" must not cover a specific workspace error.
 *
 * When the server will not admit a socket for a known workspace-level reason (the workspace needs a storage upgrade, is at
 * capacity, is busy), it sends an error frame with a code and then closes the socket. The chat renders that message as a
 * banner with its own Retry. The close, though, also looked like an outage, so the generic connection card popped up over
 * the banner and blurred the page, hiding the one message that says what to do. Retrying a connection cannot fix a storage
 * problem, so the card has no business there. A genuine network drop still shows it.
 */
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const connectHandlers = new Set<() => void>();
const disconnectHandlers = new Set<() => void>();
const errorHandlers = new Set<() => void>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    handlers.get(type)!.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: (fn: () => void) => { connectHandlers.add(fn); return () => connectHandlers.delete(fn); },
  onDisconnect: (fn: () => void) => { disconnectHandlers.add(fn); return () => disconnectHandlers.delete(fn); },
  onError: (fn: () => void) => { errorHandlers.add(fn); return () => errorHandlers.delete(fn); },
  connect: () => Promise.resolve(),
  retryMcpSetupSilently: () => false,
  conversationId: null,
  suspendReconnect: vi.fn(),
};
const fakeWs = new Proxy(base, {
  get(target, prop) {
    if (prop in target) return target[prop as string];
    // Any `onXxx(handler)` subscription the provider adds later returns an unsubscribe function, like the real service.
    if (typeof prop === 'string' && /^on[A-Z]/.test(prop)) return () => () => {};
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

import { ChatProvider } from '@/context/ChatContext';
import { LayoutProvider } from '@/context/LayoutContext';
import { ConnectionStatusModal } from '@/components/modals/ConnectionStatusModal';

const json = (body: unknown) =>
  Promise.resolve({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  } as unknown as Response);

const MIGRATION = { code: 'MIGRATION_REQUIRED', message: 'This site’s existing workspace needs a storage upgrade. Please contact the workspace administrator.', retryable: false };

const renderChat = () =>
  render(
    <LayoutProvider>
      <ChatProvider>
        <ConnectionStatusModal />
      </ChatProvider>
    </LayoutProvider>,
  );
const connect = () => act(() => { connectHandlers.forEach((fn) => fn()); });
const disconnect = () => act(() => { disconnectHandlers.forEach((fn) => fn()); });
const transportError = () => act(() => { errorHandlers.forEach((fn) => fn()); });
const card = () => screen.queryByRole('dialog');

beforeEach(() => {
  handlers.clear();
  connectHandlers.clear();
  disconnectHandlers.clear();
  errorHandlers.clear();
  localStorage.clear();
  sessionStorage.clear();
  (base.suspendReconnect as ReturnType<typeof vi.fn>).mockClear();
  vi.stubGlobal('fetch', vi.fn(() => json({})));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws', token: 't', restUrl: 'http://localhost/wp-json/', pluginUrl: 'http://localhost/plugin/', apiUrl: 'http://api.test/api', licenseKey: 'k',
  };
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('the connection card and a specific workspace error', () => {
  it('a real drop still shows "Reconnecting…" (the card is not removed)', () => {
    renderChat();
    connect();
    expect(card()).toBeNull();
    disconnect();
    expect(card()).not.toBeNull();
    expect(screen.getByText(/Reconnecting/)).toBeTruthy();
  });

  it('a transport error alone still shows "Can\'t reach the server"', () => {
    renderChat();
    connect();
    transportError();
    expect(card()).not.toBeNull();
    expect(screen.getByText(/Can't reach the server/)).toBeTruthy();
  });

  it('a non-retryable workspace error, whose close then looks like a drop, shows no card over it', () => {
    renderChat();
    act(() => emit('error', MIGRATION)); // the frame arrives first
    disconnect(); // then the server closes the socket (1013)
    expect(card()).toBeNull();
    transportError();
    expect(card()).toBeNull();
  });

  it('the same for a workspace at capacity and for one that is busy (a retryable block)', () => {
    renderChat();
    act(() => emit('error', { code: 'STORAGE_CAPACITY', message: 'Workspace storage is at capacity. Please contact the workspace administrator.', retryable: false }));
    disconnect();
    expect(card()).toBeNull();

    act(() => emit('error', { code: 'WORKSPACE_BUSY', message: 'This workspace is busy. Please retry shortly.', retryable: true }));
    disconnect();
    expect(card()).toBeNull();
  });

  it('once the socket is admitted, the block is gone and a later drop shows the card again', () => {
    renderChat();
    act(() => emit('error', MIGRATION));
    disconnect();
    expect(card()).toBeNull();

    act(() => emit('connected', {})); // admitted: the workspace problem is fixed
    connect();
    disconnect();
    expect(card()).not.toBeNull();
  });

  it('an unrelated error does not hide the card', () => {
    renderChat();
    act(() => emit('error', { message: 'Something else went wrong' }));
    disconnect();
    expect(card()).not.toBeNull();
  });
});
