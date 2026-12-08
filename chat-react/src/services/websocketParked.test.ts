/**
 * Parked sockets: a chat that is still running when another chat takes over
 * keeps its own socket. Unknown chats are never reported as parked.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  hasParkedWebSocket, takeParkedWebSocketService, parkWebSocketService,
  getWebSocketService, destroyWebSocketService, discardParkedWebSocketService,
  type WebSocketService,
} from './websocket';

type Deliverable = { deliver: (m: unknown) => void; disconnectionHandlers: Set<() => void> };
const raw = (ws: WebSocketService) => ws as unknown as Deliverable;
const permission = (requestId: string, extra: Record<string, unknown> = {}) =>
  ({ type: 'permission_request', requestId, tool: 'Bash', input: {}, ...extra });

describe('parked websocket registry', () => {
  it('reports nothing parked for an unknown conversation', () => {
    expect(hasParkedWebSocket('nope')).toBe(false);
    expect(takeParkedWebSocketService('nope')).toBe(false);
  });

  it('parking with no live socket is a no-op', () => {
    expect(() => parkWebSocketService('c1')).not.toThrow();
    expect(hasParkedWebSocket('c1')).toBe(false);
  });
});

describe('permission prompts while parked', () => {
  afterEach(() => {
    discardParkedWebSocketService('c1');
    destroyWebSocketService();
  });

  const park = (autoAllow?: () => boolean) => {
    const ws = getWebSocketService({ url: 'ws://x', token: 't' });
    const signal = vi.fn();
    const answer = vi.spyOn(ws, 'sendPermissionResponse').mockImplementation(() => {});
    parkWebSocketService('c1', signal, autoAllow);
    return { ws, signal, answer };
  };

  it('answers a request itself when auto-allow is on', () => {
    const { ws, signal, answer } = park(() => true);
    raw(ws).deliver(permission('r1'));
    expect(answer).toHaveBeenCalledWith('r1', true);
    expect(signal).not.toHaveBeenCalled();
  });

  it('delivers background preview events under their own chat before completion', () => {
    const ws = getWebSocketService({ url: 'ws://x', token: 't' });
    const events: string[] = [];
    parkWebSocketService('c1', (kind, id) => events.push(`${id}:${kind}`), undefined,
      (event, id) => events.push(`${id}:${event.type}`));
    raw(ws).deliver({ type: 'tool_use', tool: { id: 'one', name: 'Write' } });
    raw(ws).deliver({ type: 'tool_result', toolId: 'one', result: 'done' });
    raw(ws).deliver({ type: 'result', content: 'Built' });
    expect(events).toEqual(['c1:tool_use', 'c1:tool_result', 'c1:result', 'c1:done']);
  });

  it('keeps a failed chat marked as an error after result and process_end arrive', () => {
    const { ws, signal } = park();
    raw(ws).deliver({ type: 'error', message: "We couldn't resume this conversation" });
    raw(ws).deliver({ type: 'result', content: '' });
    raw(ws).deliver({ type: 'process_end' });
    expect(signal.mock.calls).toEqual([['error', 'c1']]);
  });

  it('ignores non-fatal control errors while a parked run continues', () => {
    const { ws, signal } = park();
    raw(ws).deliver({ type: 'error', message: 'Unknown message type: message_feedback' });
    raw(ws).deliver({ type: 'error', message: 'Not authenticated' });
    expect(signal).not.toHaveBeenCalled();
    raw(ws).deliver({ type: 'result', content: 'Done' });
    expect(signal).toHaveBeenCalledWith('done', 'c1');
  });

  it('holds a gated request even with auto-allow, and flags the chat', () => {
    const { ws, signal, answer } = park(() => true);
    raw(ws).deliver(permission('r1', { gate: { nonce: 'n' } }));
    expect(answer).not.toHaveBeenCalled();
    expect(signal).toHaveBeenCalledWith('question', 'c1');
  });

  it('replays a held request to the handlers wired after the chat is reopened', () => {
    const { ws } = park(() => false);
    raw(ws).deliver(permission('r1'));
    expect(takeParkedWebSocketService('c1')).toBe(true);
    const seen = vi.fn();
    ws.on('permission_request', seen);
    ws.flushReplay();
    expect(seen).toHaveBeenCalledTimes(1);
    ws.flushReplay();
    expect(seen).toHaveBeenCalledTimes(1);
  });

  it('drops a held request the backend already expired', () => {
    const { ws } = park(() => false);
    raw(ws).deliver(permission('r1'));
    raw(ws).deliver({ type: 'permission_expired', requestId: 'r1' });
    takeParkedWebSocketService('c1');
    const seen = vi.fn();
    ws.on('permission_request', seen);
    ws.flushReplay();
    expect(seen).not.toHaveBeenCalled();
  });

  it('stops reporting "stopped" once the chat is reopened', () => {
    const { ws, signal } = park();
    takeParkedWebSocketService('c1');
    raw(ws).disconnectionHandlers.forEach((h) => h());
    expect(signal).not.toHaveBeenCalledWith('stopped', 'c1');
  });
});
