import { afterEach, beforeEach, expect, it, vi } from 'vitest';
vi.mock('@/services/api', () => ({ refreshConnectionToken: () => Promise.resolve(null) }));
import { WebSocketService } from '@/services/websocket';

class Socket {
  static CONNECTING = 0; static OPEN = 1; static CLOSING = 2; static CLOSED = 3;
  static instances: Socket[] = [];
  readyState = 0;
  onopen: (() => void) | null = null;
  onclose: ((event: unknown) => void) | null = null;
  onmessage: ((event: unknown) => void) | null = null;
  onerror: (() => void) | null = null;
  constructor(_url: string) { Socket.instances.push(this); }
  send(_data: string) {}
  close() { this.readyState = 3; }
  open() { this.readyState = 1; this.onopen?.(); }
  message(data: unknown) { this.onmessage?.({ data: JSON.stringify(data) }); }
  unavailable() {
    this.message({ type: 'error', code: 'WORKSPACE_BUSY', message: 'Workspace is being prepared.', retryable: true });
    this.readyState = 3;
    this.onclose?.({ code: 1013, reason: 'Workspace preparation unavailable', wasClean: true });
  }
}
let service: WebSocketService;
beforeEach(() => {
  vi.useFakeTimers(); vi.spyOn(Math, 'random').mockReturnValue(0);
  Socket.instances = [];
  vi.stubGlobal('WebSocket', Socket);
  (window as any).__NativeWebSocket = Socket;
  (window as any).wposConfig = { wsUrl: 'ws://fixture/ws', token: 'opaque-token' };
  service = new WebSocketService({ url: 'ws://fixture/ws', token: 'opaque-token' });
});
afterEach(() => {
  service.destroy(); vi.useRealTimers(); vi.restoreAllMocks(); vi.unstubAllGlobals();
  delete (window as any).__NativeWebSocket; delete (window as any).wposConfig;
});
const socket = () => Socket.instances[Socket.instances.length - 1];

it('backs off repeated temporary admission refusals and preserves the license', async () => {
  const authErrors = vi.fn(); service.on('auth_error', authErrors);
  void service.connect(); await vi.advanceTimersByTimeAsync(0); socket().open();
  for (const delay of [1000, 2000, 4000, 8000, 15000]) {
    const count = Socket.instances.length;
    socket().unavailable();
    await vi.advanceTimersByTimeAsync(delay - 1);
    expect(Socket.instances).toHaveLength(count);
    await vi.advanceTimersByTimeAsync(1);
    expect(Socket.instances).toHaveLength(count + 1);
    socket().open();
  }
  expect(authErrors).not.toHaveBeenCalled();
});

it('resets the reconnect delay once the server admits the site', async () => {
  void service.connect(); await vi.advanceTimersByTimeAsync(0); socket().open();
  socket().unavailable(); await vi.advanceTimersByTimeAsync(1000); socket().open();
  socket().unavailable(); await vi.advanceTimersByTimeAsync(2000); socket().open();
  socket().message({ type: 'connected', sessionId: 'authorized', userId: 'site_fixture' });
  const count = Socket.instances.length;
  socket().unavailable(); await vi.advanceTimersByTimeAsync(1000);
  expect(Socket.instances).toHaveLength(count + 1);
});


it('capacity and migration suspend reconnect even with an older retryable flag', async () => {
  void service.connect(); await vi.advanceTimersByTimeAsync(0); socket().open();
  socket().message({type:'error',code:'STORAGE_CAPACITY',retryable:true,message:'Storage full'});
  socket().unavailable();
  await vi.advanceTimersByTimeAsync(60000);
  expect(Socket.instances).toHaveLength(1);
  service.resumeReconnect();
  void service.connect(); await vi.advanceTimersByTimeAsync(0); socket().open();
  socket().message({type:'error',code:'MIGRATION_REQUIRED',retryable:false,message:'Upgrade required'});
  socket().unavailable();
  await vi.advanceTimersByTimeAsync(60000);
  expect(Socket.instances).toHaveLength(2);
});

it('cancels only unsent steers from the stopped conversation', () => {
  service.setConversationId('A'); service.sendSteer('one',undefined,'a');
  service.setConversationId('B'); service.sendSteer('two',undefined,'b');
  expect(service.cancelQueuedSteers('A')).toEqual(['a']);
  expect(service.cancelQueuedSteers('A')).toEqual([]);
  expect(service.cancelQueuedSteers('B')).toEqual(['b']);
});
