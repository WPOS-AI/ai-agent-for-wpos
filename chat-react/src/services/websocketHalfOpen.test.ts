/**
 * Pins that a message sent into a dead socket is not lost.
 *
 * The bug (wpos.ai, plugin 2.7.191, Nov 9 2026): the backend logged "WebSocket
 * disconnected" for the chat, but the browser never saw a close event. Its
 * socket stayed OPEN, so the composer kept sending; send() buffered both
 * messages into a connection nobody was reading, the UI showed no error, and
 * nothing reached the backend until the page was reloaded nine minutes later.
 * The heartbeat only SENT pings and never checked that anything came back.
 *
 * Now: every user-intent frame and every heartbeat arms a liveness deadline
 * (20s) that any inbound frame clears. A missed deadline drops the socket, runs the
 * normal close path (reconnect, re-auth) and replays the unanswered frames.
 * Prompts carry a clientMessageId so the backend can refuse to run a replay of
 * one it already received (backend fix/chat-ws-idempotency).
 */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

vi.mock('@/services/api', () => ({ refreshConnectionToken: () => Promise.resolve(null) }));

import { WebSocketService } from '@/services/websocket';

class Socket {
  static CONNECTING = 0; static OPEN = 1; static CLOSING = 2; static CLOSED = 3;
  static instances: Socket[] = [];
  readyState = 0;
  sent: string[] = [];
  onopen: (() => void) | null = null;
  onclose: ((event: unknown) => void) | null = null;
  onmessage: ((event: unknown) => void) | null = null;
  onerror: (() => void) | null = null;
  constructor(_url: string) { Socket.instances.push(this); }
  send(data: string) { this.sent.push(data); }
  /* Like a half-open socket: close() never brings an onclose back. */
  close() { this.readyState = 2; }
  open() { this.readyState = 1; this.onopen?.(); }
  message(data: unknown) { this.onmessage?.({ data: JSON.stringify(data) }); }
  authenticate() { this.message({ type: 'connected', sessionId: 's', userId: 'site_fixture' }); }
  frames(type: string) { return this.sent.map((raw) => JSON.parse(raw)).filter((m) => m.type === type); }
  /* The server end really closed and the close frame did arrive. */
  serverClose() { this.readyState = 3; this.onclose?.({ code: 1006, reason: '', wasClean: false }); }
}

let service: WebSocketService;
const socket = () => Socket.instances[Socket.instances.length - 1];

const connected = async (): Promise<Socket> => {
  void service.connect();
  await vi.advanceTimersByTimeAsync(0);
  socket().open();
  socket().authenticate();
  return socket();
};

beforeEach(() => {
  vi.useFakeTimers();
  vi.spyOn(Math, 'random').mockReturnValue(0);
  Socket.instances = [];
  vi.stubGlobal('WebSocket', Socket);
  (window as any).__NativeWebSocket = Socket;
  (window as any).wposConfig = { wsUrl: 'ws://fixture/ws', token: 'opaque-token' };
  service = new WebSocketService({ url: 'ws://fixture/ws', token: 'opaque-token' });
});

afterEach(() => {
  service.destroy();
  vi.useRealTimers();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  delete (window as any).__NativeWebSocket;
  delete (window as any).wposConfig;
});

it('replays a prompt sent into a half-open socket after reconnecting', async () => {
  const dead = await connected();
  const disconnected = vi.fn();
  service.onDisconnect(disconnected);
  const replayed = vi.fn();
  service.onFlush(replayed);

  service.sendPrompt('first');
  service.sendPrompt('second');
  expect(dead.frames('prompt')).toHaveLength(2);
  expect(dead.frames('ping').length).toBeGreaterThan(0);

  // Nothing comes back: the deadline drops the socket and the UI hears about it.
  await vi.advanceTimersByTimeAsync(20_000);
  expect(disconnected).toHaveBeenCalledTimes(1);
  expect(service.isConnected).toBe(false);

  // Backoff reconnect; nothing replays before the server's 'connected' ack.
  await vi.advanceTimersByTimeAsync(1000);
  const fresh = socket();
  expect(fresh).not.toBe(dead);
  fresh.open();
  expect(fresh.frames('prompt')).toHaveLength(0);
  fresh.authenticate();

  expect(fresh.frames('prompt').map((m) => m.prompt)).toEqual(['first', 'second']);
  expect(replayed).toHaveBeenCalledTimes(1);
  expect(replayed.mock.calls[0][0].map((m: { prompt?: string }) => m.prompt)).toEqual(['first', 'second']);
  // Same idempotency key on the replay, so the backend can drop a prompt it already ran.
  const ids = dead.frames('prompt').map((m) => m.clientMessageId);
  expect(ids[0]).toEqual(expect.any(String));
  expect(ids[0]).not.toBe(ids[1]);
  expect(fresh.frames('prompt').map((m) => m.clientMessageId)).toEqual(ids);
});

it('replays a steer with the same clientMessageId, and gives one an id if the caller did not', async () => {
  const dead = await connected();
  service.sendSteer('make it blue', undefined, 'steer-1');
  service.sendSteer('and bigger');
  const ids = dead.frames('steer').map((m) => m.clientMessageId);
  expect(ids[0]).toBe('steer-1');
  expect(ids[1]).toEqual(expect.any(String));
  await vi.advanceTimersByTimeAsync(20_000);
  await vi.advanceTimersByTimeAsync(1000);
  socket().open();
  socket().authenticate();
  expect(socket().frames('steer').map((m) => m.clientMessageId)).toEqual(ids);
});

it('does not drop a socket whose pong is slower than 10s', async () => {
  const slow = await connected();
  service.sendPrompt('hello');
  await vi.advanceTimersByTimeAsync(15_000);
  slow.message({ type: 'pong' });
  await vi.advanceTimersByTimeAsync(30_000);
  expect(Socket.instances).toHaveLength(1);
});

it('does not replay after a deliberate disconnect', async () => {
  const first = await connected();
  service.sendPrompt('before the license went away');
  service.disconnect();
  void service.connect();
  await vi.advanceTimersByTimeAsync(0);
  expect(socket()).not.toBe(first);
  socket().open();
  socket().authenticate();
  expect(socket().frames('prompt')).toHaveLength(0);
});

it('caps the outbound queue and reports what it dropped', async () => {
  const first = await connected();
  const errors = vi.fn();
  service.onError(errors);
  first.serverClose();
  for (let i = 0; i < 105; i++) service.sendPrompt(`p${i}`);
  expect(errors).toHaveBeenCalledTimes(5);
  await vi.advanceTimersByTimeAsync(1000);
  socket().open();
  socket().authenticate();
  const sent = socket().frames('prompt').map((m) => m.prompt);
  expect(sent).toHaveLength(100);
  expect(sent[0]).toBe('p5');
});

it('does not replay once the server has answered', async () => {
  const live = await connected();
  service.sendPrompt('hello');
  live.message({ type: 'pong' });
  await vi.advanceTimersByTimeAsync(30_000);
  expect(Socket.instances).toHaveLength(1);
  live.serverClose();
  await vi.advanceTimersByTimeAsync(1000);
  socket().open();
  socket().authenticate();
  expect(socket().frames('prompt')).toHaveLength(0);
});

it('replays a prompt the server never answered when the close does arrive', async () => {
  const closing = await connected();
  service.sendPrompt('in flight');
  closing.serverClose();
  await vi.advanceTimersByTimeAsync(1000);
  socket().open();
  socket().authenticate();
  expect(socket().frames('prompt').map((m) => m.prompt)).toEqual(['in flight']);
});

it('detects a half-open socket from the heartbeat alone', async () => {
  const dead = await connected();
  const disconnected = vi.fn();
  service.onDisconnect(disconnected);
  await vi.advanceTimersByTimeAsync(25_000);
  expect(dead.frames('ping')).toHaveLength(1);
  await vi.advanceTimersByTimeAsync(20_000);
  expect(disconnected).toHaveBeenCalledTimes(1);
});

it('keeps a socket that answers its heartbeat', async () => {
  const live = await connected();
  for (let i = 0; i < 4; i++) {
    await vi.advanceTimersByTimeAsync(25_000);
    live.message({ type: 'pong' });
  }
  await vi.advanceTimersByTimeAsync(5_000);
  expect(Socket.instances).toHaveLength(1);
  expect(service.isConnected).toBe(true);
});

it('queues a prompt sent while closed and sends it after re-auth', async () => {
  const first = await connected();
  first.serverClose();
  service.sendPrompt('while down');
  await vi.advanceTimersByTimeAsync(1000);
  socket().open();
  expect(socket().frames('prompt')).toHaveLength(0);
  socket().authenticate();
  expect(socket().frames('prompt').map((m) => m.prompt)).toEqual(['while down']);
});

it('reconnects immediately when the network comes back instead of waiting out the backoff', async () => {
  const first = await connected();
  // Several failed attempts grow the backoff.
  first.serverClose();
  for (const delay of [1000, 2000, 4000]) {
    await vi.advanceTimersByTimeAsync(delay);
    socket().serverClose();
  }
  const count = Socket.instances.length;
  window.dispatchEvent(new Event('online'));
  await vi.advanceTimersByTimeAsync(0);
  expect(Socket.instances).toHaveLength(count + 1);
});

it('probes an open socket when the tab becomes visible again', async () => {
  const dead = await connected();
  const before = dead.frames('ping').length;
  document.dispatchEvent(new Event('visibilitychange'));
  expect(dead.frames('ping')).toHaveLength(before + 1);
  const disconnected = vi.fn();
  service.onDisconnect(disconnected);
  await vi.advanceTimersByTimeAsync(20_000);
  expect(disconnected).toHaveBeenCalledTimes(1);
});

it('stays down after an intentional disconnect', async () => {
  await connected();
  service.disconnect();
  window.dispatchEvent(new Event('online'));
  await vi.advanceTimersByTimeAsync(30_000);
  expect(Socket.instances).toHaveLength(1);
});
