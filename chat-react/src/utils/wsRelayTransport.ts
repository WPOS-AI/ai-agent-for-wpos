/**
 * WsRelayTransport — a Transport implementation for @modelcontextprotocol/sdk
 * that ships JSON-RPC frames through our existing chat WebSocket instead of
 * making direct HTTPS requests. The backend then forwards them to the
 * upstream MCP server with our OAuth bearer injected server-side, so the
 * bearer never reaches the browser.
 *
 * Wire protocol (frontend ↔ backend):
 *   → mcp_relay_request  { id, serverId, sessionId, payload: JSONRPCMessage }
 *   ← mcp_relay_response { id, ok, status, sessionId, payloads: JSONRPCMessage[] }
 *
 * Why ship `payloads` as an array: the upstream often replies in SSE format
 * (multiple JSON-RPC frames in one HTTP response). The backend parses the
 * stream and ships them all in one WS message so the SDK Client sees them
 * in order without us having to keep an open stream.
 *
 * Session handling: the backend's first response carries an Mcp-Session-Id
 * header which it relays back as `sessionId`. We store it and include it
 * on subsequent requests — same shape as StreamableHTTPClientTransport.
 */

import type {
  Transport,
  TransportSendOptions,
} from '@modelcontextprotocol/sdk/shared/transport.js';
import type {
  JSONRPCMessage,
  MessageExtraInfo,
} from '@modelcontextprotocol/sdk/types.js';
import type { WebSocketService } from '../services/websocket';
import type { WSMessage } from '../types';

interface RelayResponseMessage extends WSMessage {
  type: 'mcp_relay_response';
  id: number;
  ok: boolean;
  status?: number;
  sessionId?: string | null;
  payloads?: JSONRPCMessage[];
  error?: string;
}

export interface WsRelayTransportOptions {
  /** The shared chat WebSocketService (from ChatContext). */
  ws: WebSocketService;
  /** Registry key matching a server in mcpRelayService.RELAY_SERVERS — e.g. 'jotform'. */
  serverId: string;
}

export class WsRelayTransport implements Transport {
  /** Mcp-Session-Id stored from the last response. */
  public sessionId?: string;

  // SDK Transport callbacks
  public onclose?: () => void;
  public onerror?: (error: Error) => void;
  public onmessage?: <T extends JSONRPCMessage>(message: T, extra?: MessageExtraInfo) => void;

  private readonly ws: WebSocketService;
  private readonly serverId: string;
  private unsubscribe: (() => void) | null = null;
  private nextRequestId = 1;
  private started = false;
  private closed = false;
  /** Inflight wrapper-ids — used to surface relay-level errors via onerror. */
  private inflight = new Set<number>();

  constructor(opts: WsRelayTransportOptions) {
    this.ws = opts.ws;
    this.serverId = opts.serverId;
  }

  async start(): Promise<void> {
    if (this.started) {
      // The SDK Client may call start() implicitly; idempotency keeps the
      // contract honest even if someone double-starts a transport.
      return;
    }
    this.started = true;
    this.unsubscribe = this.ws.on<RelayResponseMessage>(
      'mcp_relay_response',
      this.handleResponse,
    );
  }

  async send(message: JSONRPCMessage, _options?: TransportSendOptions): Promise<void> {
    if (this.closed) {
      throw new Error('WsRelayTransport: send() after close()');
    }
    const id = this.nextRequestId++;
    this.inflight.add(id);
    this.ws.send({
      type: 'mcp_relay_request',
      id,
      serverId: this.serverId,
      sessionId: this.sessionId ?? null,
      payload: message,
    } as unknown as Parameters<typeof this.ws.send>[0]);
  }

  async close(): Promise<void> {
    if (this.closed) return;
    this.closed = true;
    if (this.unsubscribe) {
      this.unsubscribe();
      this.unsubscribe = null;
    }
    this.onclose?.();
  }

  setProtocolVersion(_version: string): void {
    /* Stored only for completeness; the backend relay forwards the version
     * inside the JSON-RPC payload, so we don't need to do anything here. */
  }

  private handleResponse = (msg: RelayResponseMessage) => {
    /* msg.id matches an outgoing send(). We only use it to clean up the
     * inflight set — actual JSON-RPC id correlation happens inside the SDK
     * Client by reading payload.id, so out-of-order arrival is fine. */
    if (typeof msg.id === 'number') {
      this.inflight.delete(msg.id);
    }

    // Always update sessionId — backend extracts it from the upstream's
    // Mcp-Session-Id response header. Even on errors it may carry a hint.
    if (typeof msg.sessionId === 'string' && msg.sessionId.length > 0) {
      this.sessionId = msg.sessionId;
    }

    if (!msg.ok) {
      const errMsg = msg.error || (msg.status ? `Relay HTTP ${msg.status}` : 'Relay failed');
      this.onerror?.(new Error(errMsg));
      // Still deliver any payloads (some servers return useful JSON-RPC
      // error frames alongside non-2xx status — let the SDK Client decide).
    }

    const payloads = Array.isArray(msg.payloads) ? msg.payloads : [];
    for (const payload of payloads) {
      try {
        this.onmessage?.(payload);
      } catch (err) {
        // A handler crash mustn't kill the loop — surface it via onerror
        // and move on so subsequent payloads in the same SSE batch land.
        this.onerror?.(err instanceof Error ? err : new Error(String(err)));
      }
    }
  };
}
