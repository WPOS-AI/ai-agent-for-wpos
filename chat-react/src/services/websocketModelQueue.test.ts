/**
 * Pins that a model switch survives a closed socket.
 *
 * The bug (Atif, QA: "I change the model and it's still on Opus, I refresh
 * etc"): `setModel` writes the picker state and localStorage immediately, then
 * hands `set_model` to the socket. If the socket wasn't OPEN — reconnecting
 * after a sleep, a deploy, or just a click landing during the handshake — the
 * frame was DROPPED, because only prompts and their siblings were queueable.
 *
 * Nothing surfaced. The picker read "Balanced" from that point on, the backend
 * kept spawning the tier it last heard about, and no refresh could reconcile
 * them: the client only ever *receives* the model on connect, so a preference
 * that never arrived stayed missing forever.
 *
 * A model switch is user intent exactly like a prompt, so it queues and replays.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/services/api', () => ({
  refreshConnectionToken: () => Promise.resolve(null),
}));

import { WebSocketService } from '@/services/websocket';

class FakeWebSocket {
  static instances: FakeWebSocket[] = [];
  static readonly CONNECTING = 0;
  static readonly OPEN = 1;
  static readonly CLOSING = 2;
  static readonly CLOSED = 3;

  readyState = FakeWebSocket.CONNECTING;
  sent: string[] = [];
  onopen: ((ev: unknown) => void) | null = null;
  onclose: ((ev: unknown) => void) | null = null;
  onmessage: ((ev: unknown) => void) | null = null;
  onerror: ((ev: unknown) => void) | null = null;

  constructor(public url: string) {
    FakeWebSocket.instances.push(this);
  }

  send(data: string): void {
    this.sent.push(data);
  }

  close(): void {
    this.readyState = FakeWebSocket.CLOSED;
  }

  open(): void {
    this.readyState = FakeWebSocket.OPEN;
    this.onopen?.({});
  }

  frames(type: string): Array<Record<string, unknown>> {
    return this.sent.map((raw) => JSON.parse(raw)).filter((m) => m.type === type);
  }

  /* Queued messages now flush on the server's 'connected' ack, not the raw
     open event (kanban #357 review, non-blocking 2 — flushing right after
     'auth' raced the backend's own async auth handler). Tests that open the
     socket and expect a queued send to replay need to simulate this ack. */
  serverAuthenticates(): void {
    this.onmessage?.({ data: JSON.stringify({ type: 'connected', sessionId: 'test-session', userId: 'test-user' }) });
  }
}

const lastSocket = (): FakeWebSocket =>
  FakeWebSocket.instances[FakeWebSocket.instances.length - 1];

const flush = async (): Promise<void> => {
  await Promise.resolve();
  await Promise.resolve();
  await Promise.resolve();
};

beforeEach(() => {
  FakeWebSocket.instances = [];
  vi.stubGlobal('WebSocket', FakeWebSocket);
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'opaque-token',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('set_model on a socket that is not open', () => {
  it('is queued and replayed once the socket opens', async () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });
    ws.connect();
    await flush();

    const socket = lastSocket();
    expect(socket.readyState).toBe(FakeWebSocket.CONNECTING);

    // The user flips the picker mid-handshake.
    ws.setModel('sonnet');
    expect(socket.frames('set_model')).toHaveLength(0);

    socket.open();
    await flush();
    // Not yet replayed — the socket is open but the server hasn't
    // authenticated it yet.
    expect(socket.frames('set_model')).toHaveLength(0);

    socket.serverAuthenticates();
    await flush();

    const replayed = socket.frames('set_model');
    expect(replayed).toHaveLength(1);
    expect(replayed[0].model).toBe('sonnet');
  });

  it('does not report the switch as a dropped message', async () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });
    const errors: Array<Error | Event> = [];
    ws.onError((err) => errors.push(err));
    ws.connect();
    await flush();

    /* The old behavior notified error handlers instead of queueing. That is not
       merely noisy: it is the only signal the switch was lost, and it fires on
       a path the UI treats as a connection blip — so the user was told nothing
       while the picker went on claiming the new tier. */
    ws.setModel('opus');
    expect(errors).toHaveLength(0);
  });

  it('holds a message sent after open but before the server authenticates (no "Not authenticated" loss)', async () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });
    ws.connect();
    await flush();

    const socket = lastSocket();
    socket.open();
    await flush();

    ws.setModel('opus');
    expect(socket.frames('set_model')).toHaveLength(0);

    socket.serverAuthenticates();
    await flush();
    expect(socket.frames('set_model')).toHaveLength(1);
  });

  it('sends straight through when the socket is open and authenticated', async () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });
    ws.connect();
    await flush();

    const socket = lastSocket();
    socket.open();
    socket.serverAuthenticates();
    await flush();

    ws.setModel('opus');
    const frames = socket.frames('set_model');
    expect(frames).toHaveLength(1);
    expect(frames[0].model).toBe('opus');
  });
});


describe('per-chat provider switching', () => {
  it('replays a disconnected choice for its original chat even if the viewed chat changes', async () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });
    ws.connect(); await flush();
    const socket = lastSocket();
    expect(ws.setRuntimeSelection('codex', 'chat-a')).toBe(true);
    ws.setConversationId('chat-b');
    socket.open(); socket.serverAuthenticates(); await flush();
    expect(socket.frames('set_runtime_selection')).toEqual([{ type: 'set_runtime_selection', model: 'codex', conversationId: 'chat-a' }]);
    ws.disconnect();
  });

  it('replays an account default change as set_default_model, not set_model', async () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });
    ws.connect(); await flush();
    const socket = lastSocket();
    expect(ws.setDefaultModel('opus')).toBe(true);
    socket.open(); socket.serverAuthenticates(); await flush();
    expect(socket.frames('set_default_model')).toEqual([{ type: 'set_default_model', model: 'opus' }]);
    expect(socket.frames('set_model')).toEqual([]);
    ws.disconnect();
  });
});
