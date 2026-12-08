import { workspaceAdmissionStatus } from '../utils/workspaceAdmission';
import type { WSMessage, WSMessageType, AuthMessage, PromptMessage, UploadedFile } from '../types';
import { blockedCapabilities } from '../constants/panelCapabilities';
import { readAutoPlan } from '../utils/autoPlan';
import { extractAskBlock, extractNumberedQuestion } from '../utils/askBlock';
import { refreshConnectionToken } from './api';
import { isAnalyticsEnabled } from '../utils/analytics';
import { generateUniqueId } from '../utils/id';

// S10: Gate all noisy [WS-DEBUG] console output behind a single debug flag so
// production builds stay quiet. Enable at runtime via `localStorage.WS_DEBUG="1"`
// or `window.__WS_DEBUG = true` (read defensively in case neither exists).
const WS_DEBUG: boolean = (() => {
  try {
    if (typeof window !== 'undefined' && (window as any).__WS_DEBUG) return true;
    if (typeof localStorage !== 'undefined' && localStorage.getItem('WS_DEBUG') === '1') return true;
  } catch {
    /* localStorage may be unavailable (privacy mode) — ignore */
  }
  return false;
})();

const wsDebug = (...args: unknown[]): void => {
  if (WS_DEBUG) console.log(...args);
};
const wsTrace = (...args: unknown[]): void => {
  if (WS_DEBUG) console.trace(...args);
};

// S5: cap the processedToolKeys Set so it cannot grow unbounded over a long
// session. When the cap is exceeded we drop the oldest entries (FIFO via Set
// iteration order). 5000 is generous for a single conversation's tool traffic.
const MAX_PROCESSED_TOOL_KEYS = 5000;

// The connection JWT the page was rendered with lives ~15 minutes, but a chat
// tab routinely stays open for hours. Any reconnect after that window (laptop
// sleep, backend deploy, backgrounded tab, flaky wifi) would hand the backend
// an expired token, get `auth_error` back, and bounce a perfectly licensed site
// to the "Time to reconnect / your license key was removed" screen. So: mint a
// fresh token BEFORE opening a socket whenever the one we hold has less than
// this much life left.
const TOKEN_MIN_TTL_MS = 60_000;

// Upper bound on frames held for replay. Far above anything a person types
// while a socket is down; it only stops a stuck loop from growing forever.
const MAX_OUTBOUND_QUEUE = 100;

type MessageHandler<T = WSMessage> = (message: T) => void;
type ConnectionHandler = () => void;
type ErrorHandler = (error: Event | Error) => void;

interface WebSocketServiceOptions {
  url: string;
  token: string;
  analyticsConsent?: boolean;
  reconnectAttempts?: number;
  reconnectDelay?: number;
  connectionTimeout?: number;
  heartbeatInterval?: number;
  /** How long a probe ping may go without ANY frame coming back before the
   *  socket is treated as dead (half-open) and replaced. */
  livenessTimeout?: number;
}

type OutboundMessage = WSMessage | AuthMessage | PromptMessage;


/** 'free' (WordPress.org package) or 'full' (direct build), from wposConfig. */
function currentEdition(): 'free' | 'full' {
  try {
    const e = (window as any).wposConfig?.edition;
    return e === 'free' ? 'free' : 'full';
  } catch {
    return 'full';
  }
}

export class WebSocketService {
  private ws: WebSocket | null = null;
  private options: Required<Omit<WebSocketServiceOptions, 'analyticsConsent'>> & { analyticsConsent?: boolean };
  private reconnectCount = 0;
  private heartbeatTimer: ReturnType<typeof setInterval> | null = null;
  private connectionTimer: ReturnType<typeof setTimeout> | null = null;
  private messageHandlers = new Map<WSMessageType | '*', Set<MessageHandler>>();
  private connectionHandlers = new Set<ConnectionHandler>();
  private disconnectionHandlers = new Set<ConnectionHandler>();
  private errorHandlers = new Set<ErrorHandler>();
  private seenMessages = new Map<string, number>();
  private processedToolKeys = new Set<string>();
  private isDestroyed = false;
  /* Set once the backend has told us this site's LICENSE is the problem, not
     the token. Everything below the socket assumes a rejection is temporary —
     attemptReconnect() retries forever by design, because a backend deploy must
     not strand a chat tab — and against a revoked license that assumption turns
     into a request every few seconds, each one minting a fresh connection token
     first, for as long as the reconnect screen is open. Sticky on purpose: the
     way back in is pasting a key, which reloads the page. */
  private reconnectSuspended = false;
  private currentConversationId: string | null = null;
  private siteId: string | null = null;
  private pluginVersion: string | null = null;
  private restUrl: string | null = null;
  private preferredEditor: string | null = null;
  private uiLanguage: string | null = null;
  private mcpSetupPending = false;
  // Once MCP setup has completed successfully at least once this session, a
  // LATER failure is almost always a transient reconnect re-setup (the socket
  // dropped while the tab was backgrounded and 'connected' re-ran setupMcp).
  // These two fields let us silently retry such failures instead of surfacing
  // "Internal error during MCP setup" to the user. See retryMcpSetupSilently().
  private mcpEverSucceeded = false;
  private mcpSetupRetries = 0;
  private mcpRetryTimer: ReturnType<typeof setTimeout> | null = null;
  // S3: messages submitted while the socket is not OPEN are queued here and
  // flushed in order on the next onopen, instead of being silently dropped.
  private outboundQueue: OutboundMessage[] = [];
  /* Half-open sockets. A socket whose far end is gone (backend restart behind a
     proxy, NAT timeout, laptop sleep, wifi hop) often never delivers a close
     event: readyState stays OPEN, send() buffers into the void without
     throwing, and the chat looks connected while every message is lost. The
     old heartbeat only SENT pings and never checked that anything came back,
     so nothing ever noticed. Now every probe ping arms a deadline that any
     inbound frame clears; a missed deadline drops the socket and runs the
     normal close path (reconnect with backoff, re-auth, replay). */
  private livenessTimer: ReturnType<typeof setTimeout> | null = null;
  /* User-intent frames written to the CURRENT socket with no inbound frame seen
     since. If that socket turns out to be dead they go back to the head of
     outboundQueue and replay after the next 'connected', instead of being lost. */
  private unconfirmed: OutboundMessage[] = [];
  private reconnectTimer: ReturnType<typeof setTimeout> | null = null;
  private flushHandlers = new Set<(messages: OutboundMessage[]) => void>();
  private lifecycleAttached = false;

  constructor(options: WebSocketServiceOptions) {
    this.options = {
      reconnectAttempts: 10,
      reconnectDelay: 1000,
      connectionTimeout: 10000,
      heartbeatInterval: 25000,
      /* Generous on purpose: older backends answer `ping` only after a
         database revalidation, and a slow database must not drop every client
         at once. Any inbound frame (stream events included) counts. */
      livenessTimeout: 20000,
      ...options,
    };
    this.attachLifecycleListeners();
  }

  connect(conversationId?: string): Promise<void> {
    return new Promise((resolve, reject) => {
      // S2/S6: single "settled" guard ensures this promise can resolve OR
      // reject at most once, no matter which path (open / close / timeout /
      // error) fires first or how many fire.
      let settled = false;
      const settleResolve = () => {
        if (settled) return;
        settled = true;
        resolve();
      };
      const settleReject = (err: Error) => {
        if (settled) return;
        settled = true;
        reject(err);
      };

      if (this.isDestroyed) {
        wsDebug('[WS-DEBUG] connect() rejected — destroyed');
        settleReject(new Error('WebSocket service has been destroyed'));
        return;
      }

      if (this.reconnectSuspended) {
        wsDebug('[WS-DEBUG] connect() rejected — reconnect suspended (license)');
        settleReject(new Error('WebSocket reconnect suspended'));
        return;
      }

      // S7: update the conversation id even on the early-return paths, so a
      // caller passing a new conversationId while already OPEN/CONNECTING is
      // not silently ignored.
      if (conversationId) {
        this.currentConversationId = conversationId;
      }

      if (this.ws?.readyState === WebSocket.OPEN) {
        wsDebug('[WS-DEBUG] connect() skipped — already OPEN');
        settleResolve();
        return;
      }

      // S2: if a socket is already CONNECTING, do NOT resolve immediately
      // (callers would then send to a not-open socket). Instead attach to the
      // pending socket's open/close so this promise mirrors the real outcome.
      if (this.ws?.readyState === WebSocket.CONNECTING) {
        wsDebug('[WS-DEBUG] connect() — attaching to in-flight CONNECTING socket');
        const pending = this.ws;
        const prevOnOpen = pending.onopen;
        const prevOnClose = pending.onclose;
        pending.onopen = (ev) => {
          prevOnOpen?.call(pending, ev);
          settleResolve();
        };
        pending.onclose = (ev) => {
          prevOnClose?.call(pending, ev);
          settleReject(new Error('WebSocket closed before opening'));
        };
        return;
      }

      this.currentConversationId = conversationId || null;

      // Expired/near-expiry JWT — renew it first, otherwise the handshake below
      // is rejected and the app drops to the license screen (see
      // TOKEN_MIN_TTL_MS). Best-effort: if the mint fails we still open the
      // socket, and the auth_error recovery path in ChatContext takes over.
      if (this.isTokenStale()) {
        wsDebug('[WS-DEBUG] connect() — token expired/near-expiry, renewing before handshake');
        this.renewToken()
          .catch(() => undefined)
          .then(() => this.openSocket(conversationId, settleResolve, settleReject));
        return;
      }

      this.openSocket(conversationId, settleResolve, settleReject);
    });
  }

  /**
   * Open the socket and wire its handlers. Split out of connect() so the token
   * renewal above can await before this runs; every guard connect() performs is
   * re-checked here because an await may have let another connect() in.
   */
  private openSocket(
    conversationId: string | undefined,
    settleResolve: () => void,
    settleReject: (err: Error) => void
  ): void {
    if (this.isDestroyed) {
      settleReject(new Error('WebSocket service has been destroyed'));
      return;
    }
    if (this.ws?.readyState === WebSocket.OPEN) {
      wsDebug('[WS-DEBUG] openSocket() skipped — already OPEN');
      settleResolve();
      return;
    }
    if (this.ws?.readyState === WebSocket.CONNECTING) {
      wsDebug('[WS-DEBUG] openSocket() — attaching to in-flight CONNECTING socket');
      const pending = this.ws;
      const prevOnOpen = pending.onopen;
      const prevOnClose = pending.onclose;
      pending.onopen = (ev) => {
        prevOnOpen?.call(pending, ev);
        settleResolve();
      };
      pending.onclose = (ev) => {
        prevOnClose?.call(pending, ev);
        settleReject(new Error('WebSocket closed before opening'));
      };
      return;
    }

    wsDebug('[WS-DEBUG] connect() creating new WebSocket, readyState:', this.ws?.readyState, 'convoId:', conversationId);
    wsTrace('[WS-DEBUG] connect() call stack');

    try {
      // Use saved native WebSocket constructor to avoid PostHog/rrweb interference
      const WS: typeof WebSocket = (window as any).__NativeWebSocket || WebSocket;
      this.ws = new WS(this.options.url);

      this.connectionTimer = setTimeout(() => {
        if (this.ws?.readyState !== WebSocket.OPEN) {
          wsDebug('[WS-DEBUG] connection timeout — closing WS, readyState:', this.ws?.readyState);
          // S2/S6: null onopen before closing so a late open can't also fire
          // (which would resolve + start heartbeat on a socket we just tore
          // down). The settled-guard would block the double-resolve anyway,
          // but this prevents the live-socket teardown side effects too.
          if (this.ws) this.ws.onopen = null;
          this.ws?.close();
          settleReject(new Error('Connection timeout'));
        }
      }, this.options.connectionTimeout);

      this.ws.onopen = () => {
        this.serverReady = false;
        wsDebug('[WS-DEBUG] onopen fired');
        this.clearConnectionTimer();
        this.startHeartbeat();
        this.authenticate(conversationId);
        /* S3's queued messages are flushed from handleMessage() on the
           server's 'connected' ack, NOT here. Flushing right after sending
           'auth' races the backend's own async auth handler (kanban #357
           review, non-blocking 2): the socket is OPEN the instant this fires,
           but the server hasn't necessarily finished setting
           `ws.authenticated = true` yet — a queued message sent this early
           can arrive at a `ws.on('message', async …)` handler that still
           sees `ws.authenticated === false`, gets rejected with a
           `{type:'error', message:'Not authenticated'}` the server never
           queues or retries, and is gone for good. Waiting for 'connected'
           costs one network round-trip and closes the race at its source. */
        this.connectionHandlers.forEach((handler) => handler());
        settleResolve();
      };

      this.ws.onmessage = (event) => {
        this.noteInbound();
        this.handleMessage(event);
      };

      this.ws.onclose = (event) => {
        wsDebug('[WS-DEBUG] onclose fired — code:', event.code, 'reason:', event.reason, 'wasClean:', event.wasClean);
        wsTrace('[WS-DEBUG] onclose call stack');
        this.requeueUnconfirmed();
        this.cleanup();
        this.disconnectionHandlers.forEach((handler) => handler());
        // S2: if the socket closed before ever opening, reject this connect()
        // promise rather than leaving it pending forever.
        settleReject(new Error('WebSocket closed before opening'));
        this.attemptReconnect();
      };

      this.ws.onerror = (error) => {
        wsDebug('[WS-DEBUG] onerror fired', error);
        this.errorHandlers.forEach((handler) => handler(error));
      };
    } catch (error) {
      settleReject(error instanceof Error ? error : new Error(String(error)));
    }
  }

  /** Stop reconnecting for good — the handshake is being refused for a reason
   *  no retry can fix (license revoked / site removed). Pair it with
   *  disconnect(): this stops the NEXT attempt, disconnect() drops the socket
   *  that is open now. */
  suspendReconnect(): void {
    this.reconnectSuspended = true;
  }

  /** Let the socket try again — the reason it was suspended is gone (a fresh
   *  license landed without a page reload). */
  resumeReconnect(): void {
    this.reconnectSuspended = false;
    this.reconnectCount = 0;
  }

  disconnect(): void {
    /* Deliberate (license gone, site mismatch, auth retry): whatever went out
       on this socket is not replayed on some later connect. */
    this.unconfirmed = [];
    this.cleanup();
    if (this.ws) {
      this.ws.onclose = null;
      this.ws.close();
      this.ws = null;
    }
  }

  // Message types that are safe to buffer and replay on reconnect. These are
  // user-intent actions whose loss is what callers actually notice (S3).
  // Volatile/transient types (ping, auth — re-sent on open anyway) are NOT
  // queued to avoid replaying stale control frames.
  private static readonly QUEUEABLE_TYPES = new Set<string>([
    'prompt',
    // A steer is user intent like any other — replay it after a reconnect
    // rather than dropping it (#1290 A).
    'steer',
    'abort',
    'question_answer',
    'permission_response',
    'revision_selection',
    /* A model switch is user intent too, and dropping it diverges the UI from
       the engine permanently: the picker and localStorage flip immediately, so
       the user sees "Balanced" while the backend keeps spawning the tier it
       last heard about, with nothing on screen to say the change never landed.
       Queue it and replay on reconnect like any other intent. */
    'set_model',
    'set_runtime_selection',
    // Account default from Settings; carries no conversation, so replaying it
    // after a reconnect writes exactly what the user asked for.
    'set_default_model',
  ]);

  // S3: returns true if the message was sent or safely queued, false if it had
  // to be dropped. Callers that historically treated this as `void` are
  // unaffected; callers that care can inspect the boolean.
  /* True once the server's 'connected' ack arrived on THIS socket. An OPEN socket
     is not yet authenticated: a user-intent message sent in that window is rejected
     with 'Not authenticated' and lost (the turn then sits on "Thinking" forever), so
     queueable messages wait for the ack instead. */
  private serverReady = false;
  private authStallTimer: ReturnType<typeof setTimeout> | null = null;

  send(message: WSMessage | AuthMessage | PromptMessage): boolean {
    const type = (message as { type?: string })?.type;
    if (this.ws?.readyState === WebSocket.OPEN && !this.serverReady && !this.isDestroyed
      && type && WebSocketService.QUEUEABLE_TYPES.has(type)) {
      this.enqueue(message);
      /* Watchdog: if the server never acks (auth hung, half-open socket), don't sit on
         "Thinking" until a hard refresh — drop this socket so the normal reconnect
         re-authenticates and replays the queue. */
      if (!this.authStallTimer) {
        this.authStallTimer = setTimeout(() => {
          this.authStallTimer = null;
          if (!this.serverReady && this.ws?.readyState === WebSocket.OPEN) {
            wsDebug('[WS-DEBUG] auth stalled — recycling socket');
            this.ws.close();
          }
        }, 8000);
      }
      return true;
    }
    if (this.ws?.readyState !== WebSocket.OPEN) {
      const type = (message as any)?.type as string | undefined;
      // S3: queue user-intent messages so they are flushed once the socket
      // (re)opens, instead of being silently lost.
      if (!this.isDestroyed && type && WebSocketService.QUEUEABLE_TYPES.has(type)) {
        wsDebug('[WS-DEBUG] send() queued (not OPEN) — readyState:', this.ws?.readyState, 'msg type:', type);
        this.enqueue(message);
        return true;
      }
      // Non-queueable (or destroyed): surface a clear failure instead of a
      // silent drop. Notify error handlers so the caller can react.
      wsDebug('[WS-DEBUG] send() dropped — readyState:', this.ws?.readyState, 'msg type:', type);
      this.errorHandlers.forEach((handler) =>
        handler(new Error(`WebSocket not open; dropped message of type "${type ?? 'unknown'}"`))
      );
      return false;
    }
    this.ws.send(JSON.stringify(message));
    if (type && WebSocketService.QUEUEABLE_TYPES.has(type)) this.expectDelivery(message);
    return true;
  }

  private enqueue(message: OutboundMessage): void {
    this.outboundQueue.push(message);
    this.capQueue();
  }

  private capQueue(): void {
    while (this.outboundQueue.length > MAX_OUTBOUND_QUEUE) {
      const dropped = this.outboundQueue.shift();
      const type = (dropped as { type?: string } | undefined)?.type;
      this.errorHandlers.forEach((handler) =>
        handler(new Error(`Outbound queue full; dropped oldest message of type "${type ?? 'unknown'}"`))
      );
    }
  }

  /* A user-intent frame just went out on an OPEN socket. Keep it until the
     server proves it is alive (any inbound frame), and ping now so a dead
     socket is found within livenessTimeout instead of at the next heartbeat. */
  private expectDelivery(message: OutboundMessage): void {
    this.unconfirmed.push(message);
    if (this.unconfirmed.length > MAX_OUTBOUND_QUEUE) this.unconfirmed.shift();
    this.probe();
  }

  /** Ping, and drop the socket if nothing at all comes back in time. */
  private probe(): void {
    const ws = this.ws;
    if (!ws || ws.readyState !== WebSocket.OPEN) return;
    try {
      ws.send(JSON.stringify({ type: 'ping' }));
    } catch {
      /* a dead socket may throw — the deadline below handles it */
    }
    // An armed deadline is the earlier, stricter one; keep it.
    if (this.livenessTimer) return;
    this.livenessTimer = setTimeout(() => {
      this.livenessTimer = null;
      if (this.ws !== ws) return;
      wsDebug('[WS-DEBUG] no frame within livenessTimeout — dropping half-open socket');
      this.dropDeadSocket(ws);
    }, this.options.livenessTimeout);
  }

  private noteInbound(): void {
    this.unconfirmed = [];
    if (this.livenessTimer) {
      clearTimeout(this.livenessTimer);
      this.livenessTimer = null;
    }
  }

  /* Tear down a socket the browser still reports as OPEN. close() on a dead
     connection may not fire onclose for a long time (the close handshake has
     nobody to answer it), so detach the handlers and run the close path now. */
  private dropDeadSocket(ws: WebSocket): void {
    if (this.ws !== ws) return;
    const onclose = ws.onclose;
    ws.onopen = null;
    ws.onmessage = null;
    ws.onerror = null;
    ws.onclose = null;
    this.ws = null;
    try {
      ws.close(4000, 'Heartbeat timeout');
    } catch {
      /* already closing */
    }
    onclose?.call(ws, { code: 4000, reason: 'Heartbeat timeout', wasClean: false } as CloseEvent);
  }

  /** Called with the queued user-intent frames right after they were replayed
   *  on a fresh, authenticated socket (e.g. a prompt sent into a dead socket). */
  onFlush(handler: (messages: OutboundMessage[]) => void): () => void {
    this.flushHandlers.add(handler);
    return () => this.flushHandlers.delete(handler);
  }

  /* Coming back to the tab or the network is exactly when a socket has most
     likely died quietly (sleep, wifi change). Check it now rather than waiting
     out a heartbeat or a backoff delay that grew while nobody was looking. */
  private handleWake = (): void => {
    if (this.isDestroyed || this.reconnectSuspended) return;
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
    const state = this.ws?.readyState;
    if (state === WebSocket.OPEN) {
      if (this.serverReady) this.probe();
      return;
    }
    if (state === WebSocket.CONNECTING) return;
    // Only short-circuit a reconnect that is already scheduled; a socket that
    // was disconnected on purpose (license, site mismatch) stays down.
    if (!this.reconnectTimer) return;
    clearTimeout(this.reconnectTimer);
    this.reconnectTimer = null;
    this.reconnectCount = 0;
    this.connect(this.currentConversationId || undefined).catch((error) => {
      if (WS_DEBUG) console.error('Wake reconnect failed:', error);
    });
  };

  private attachLifecycleListeners(): void {
    if (this.lifecycleAttached || typeof window === 'undefined') return;
    this.lifecycleAttached = true;
    window.addEventListener('online', this.handleWake);
    if (typeof document !== 'undefined') document.addEventListener('visibilitychange', this.handleWake);
  }

  private detachLifecycleListeners(): void {
    if (!this.lifecycleAttached) return;
    this.lifecycleAttached = false;
    window.removeEventListener('online', this.handleWake);
    if (typeof document !== 'undefined') document.removeEventListener('visibilitychange', this.handleWake);
  }

  // S3: replay queued user-intent messages in FIFO order after (re)connect.
  private flushOutboundQueue(): void {
    if (this.outboundQueue.length === 0) return;
    const queued = this.outboundQueue;
    this.outboundQueue = [];
    const sent: OutboundMessage[] = [];
    for (const message of queued) {
      if (this.ws?.readyState === WebSocket.OPEN) {
        this.ws.send(JSON.stringify(message));
        this.unconfirmed.push(message);
        sent.push(message);
      } else {
        // Socket dropped mid-flush — re-queue the remainder for next open.
        this.outboundQueue.push(message);
      }
    }
    if (sent.length === 0) return;
    this.probe();
    this.flushHandlers.forEach((handler) => handler(sent));
  }

  sendPrompt(content: string, files?: UploadedFile[], resumePausedTask?: boolean, conversationRefs?: string[]): void {
    /* Withheld panels ride EVERY prompt, not the session handshake.
       A toggle can be flipped mid-conversation, and a copy taken when the
       socket opened would keep honouring the old state until the client
       happened to reload. Computed fresh here so the newest answer always
       wins. Empty (and omitted) on a site that is not handed over. */
    const blocked = blockedCapabilities();

    const message: PromptMessage = {
      type: 'prompt',
      // Stable across a replay, so the backend can tell a resend from a new turn.
      clientMessageId: generateUniqueId(),
      prompt: content,
      conversationId: this.currentConversationId || undefined,
      files,
      resumePausedTask,
      ...(blocked.length > 0 ? { blockedCapabilities: blocked } : {}),
      /* Auto plan (ST-01): read per prompt, so the first message of a new
         chat carries it too. The backend gates writes until a plan is approved. */
      ...(readAutoPlan() ? { autoPlan: true } : {}),
      ...(conversationRefs && conversationRefs.length > 0 ? { conversationRefs } : {}),
    };
    this.send(message);
  }

  /**
   * Deliver a message INTO the turn already running (#1290 A).
   *
   * Distinct from sendPrompt: the backend writes this straight to the live
   * CLI's stdin, so the agent picks it up at its next tool-use boundary and
   * revises its plan within the SAME run. Ordering is the socket's — stdin is
   * FIFO, so three of these arrive as three instructions in the order sent.
   * If no turn is actually in flight the backend falls back to treating it as
   * an ordinary prompt, so this is always safe to call.
   *
   * `files` are already-uploaded attachments; the backend folds them into
   * the injected message the same way it does for a prompt (images as native
   * blocks, other files as references).
   */
  sendSteer(content: string, files?: UploadedFile[], clientMessageId?: string): void {
    this.send({
      type: 'steer',
      // Always present and stable across a replay: the backend drops a repeat.
      clientMessageId: clientMessageId || generateUniqueId(),
      prompt: content,
      conversationId: this.currentConversationId || undefined,
      ...(files && files.length > 0 ? { files } : {}),
    } as unknown as WSMessage);
  }

  sendPermissionResponse(requestId: string, approved: boolean, gateAck?: string): void {
    this.send({
      type: 'permission_response',
      requestId,
      approved,
      ...(gateAck ? { gateAck } : {}),
    } as WSMessage);
  }

  cancelQueuedSteers(conversationId: string | null): string[] {
    const cancelled: string[] = [];
    this.outboundQueue = this.outboundQueue.filter(message => {
      const m = message as unknown as { type: string; conversationId?: string; clientMessageId?: string };
      if (m.type !== 'steer' || (m.conversationId || null) !== conversationId) return true;
      if (m.clientMessageId) cancelled.push(m.clientMessageId);
      return false;
    });
    return cancelled;
  }

  /** `shownText` is the reply as rendered when Stop was clicked, so the saved copy matches the screen. */
  abort(reason?: string, shownText?: string): void {
    this.send({ type: 'abort', reason, ...(shownText ? { shownText } : {}) } as WSMessage);
  }

  /** Persist a thumbs up/down rating for an assistant message (null clears it). */
  sendMessageFeedback(messageId: string, feedback: 'up' | 'down' | null): void {
    this.send({ type: 'message_feedback', messageId, feedback } as unknown as WSMessage);
  }

  /** `effort` omitted keeps the chat's saved level (the backend validates it). */
  setRuntimeSelection(model: string, conversationId: string | null, effort?: string): boolean {
    return this.send({ type: 'set_runtime_selection', model, conversationId, ...(effort ? { effort } : {}) } as WSMessage);
  }

  /** Account default for new chats; acknowledged by `model_default`. */
  setDefaultModel(model: 'sonnet' | 'opus'): boolean {
    return this.send({ type: 'set_default_model', model } as WSMessage);
  }

  getRuntimeSelection(conversationId: string | null): void {
    this.send({ type: 'get_runtime_selection', conversationId } as WSMessage);
  }

  setModel(model: string): void {
    this.send({ type: 'set_model', model } as WSMessage);
  }

  sendQuestionAnswer(toolUseId: string, answers: Record<string, string | string[]>): void {
    this.send({
      type: 'question_answer',
      toolId: toolUseId,
      answers,
    } as WSMessage);
  }

  sendRevisionSelection(toolUseId: string, revisionId: number): void {
    this.send({
      type: 'revision_selection',
      toolId: toolUseId,
      revisionId,
    } as WSMessage);
  }

  switchAgent(agentId: string): void {
    this.send({
      type: 'switch_agent',
      agentId,
    } as WSMessage);
  }

  getCurrentAgent(): void {
    this.send({
      type: 'get_current_agent',
    } as WSMessage);
  }

  sendPreviewCommand(type: WSMessageType, params?: Record<string, unknown>): void {
    this.send({ type, ...params } as WSMessage);
  }

  setSiteId(siteId: string): void {
    this.siteId = siteId;
  }

  /** Adopt a freshly-minted connection token for the next handshake (also
   *  written back to the shared config so HTTP calls pick it up). */
  setToken(token: string): void {
    if (!token) return;
    this.options.token = token;
    const config = window.wposConfig ?? window.wpchatNext;
    if (config) config.token = token;
  }

  /** Mint a fresh connection token and adopt it. `force` bypasses PHP's token
   *  cache — used when the token we hold was actively REJECTED by the backend,
   *  not merely aged out, since the cached copy is then just as dead. */
  async renewToken(force = false): Promise<string | null> {
    const token = await refreshConnectionToken(force);
    if (token) this.setToken(token);
    return token;
  }

  setPluginVersion(version: string): void {
    this.pluginVersion = version;
  }

  setRestUrl(url: string): void {
    this.restUrl = url;
  }

  /** Preferred page builder (e.g. 'gutenberg' | 'elementor') — forwarded in the
   *  setup_mcp_for_site handshake so the backend builds pages with it. */
  setPreferredEditor(editor: string): void {
    this.preferredEditor = editor;
  }

  /** UI language the user picked in Settings → Language (e.g. 'ur') —
   *  forwarded in the setup_mcp_for_site handshake so the backend can answer
   *  in it. Sent on the next handshake; a switch does not restart the agent. */
  setUiLanguage(language: string): void {
    this.uiLanguage = language;
  }

  setupMcp(): void {
    if (!this.siteId) {
      console.warn('Cannot setup MCP: siteId not set');
      return;
    }
    if (this.mcpSetupPending) return;
    this.mcpSetupPending = true;
    this.send({
      type: 'setup_mcp_for_site',
      siteId: this.siteId,
      pluginVersion: this.pluginVersion,
      edition: currentEdition(),
      restUrl: this.restUrl,
      preferredEditor: this.preferredEditor,
      uiLanguage: this.uiLanguage,
    } as WSMessage);
  }

  /**
   * Re-run the site MCP handshake after a FIRST-PARTY connector (Figma,
   * Stitch, WooCommerce, Google) connects.
   *
   * Composio toolkits ride composio_reload_request, whose backend handler
   * only rewrites the composio-site / composio-account entries. First-party
   * connectors are not Composio rows at all — their .mcp.json entry is
   * written by handleSetupMcpForSite from the stored site credentials, so
   * until setup runs again the entry simply does not exist on disk and a
   * process cycle alone would restart Claude onto the same config.
   *
   * forceKill makes the backend cycle Claude even when no other server
   * changed (it defers to the next prompt if a turn is mid-flight), which
   * is what makes the new tools live on the next message instead of only
   * after a full page reload.
   *
   * Deliberately bypasses the mcpSetupPending latch: that flag guards the
   * once-per-connection handshake, and this is an intentional re-run.
   *
   * Best-effort, and the readyState guard below is what makes that true.
   * setup_mcp_for_site is not in QUEUEABLE_TYPES, so on a non-OPEN socket
   * send() takes the drop path and notifies the error handlers — which lands
   * on setConnectionStatus('error'). A backgrounded tab during a long OAuth
   * popup is enough to hit that, and the user would see "connected — usable
   * on your next message" next to an errored connection. Returning early
   * costs nothing: the connect already succeeded and the credentials are
   * stored, and reconnect's 'connected' handler re-runs setupMcp() anyway,
   * so the connector still lands. setupMcp() needs no such guard — it is
   * only ever called from that handler, where the socket is open.
   */
  refreshMcpForConnector(): void {
    if (!this.siteId) {
      console.warn('Cannot refresh MCP for connector: siteId not set');
      return;
    }
    if (this.ws?.readyState !== WebSocket.OPEN) {
      console.warn('Cannot refresh MCP for connector: socket not open; reconnect will re-run setup');
      return;
    }
    this.send({
      type: 'setup_mcp_for_site',
      siteId: this.siteId,
      pluginVersion: this.pluginVersion,
      edition: currentEdition(),
      restUrl: this.restUrl,
      preferredEditor: this.preferredEditor,
      uiLanguage: this.uiLanguage,
      forceKill: true,
    } as WSMessage);
  }

  /**
   * Ask the backend to pick up a freshly-connected Composio toolkit.
   * Backend waits for Claude idle, rewrites .mcp.json (idempotent),
   * cycles the Claude process with suppressed process_end, and replies
   * with composio_reload_ready. No synthetic chat message is injected.
   */
  requestComposioReload(toolkit: string, displayName: string): void {
    this.send({
      type: 'composio_reload_request',
      toolkit,
      displayName,
    } as WSMessage);
  }

  resetMcpSetup(): void {
    this.mcpSetupPending = false;
  }

  /** Called when the backend confirms MCP setup completed (mcp_setup_complete).
   *  Records that MCP has worked at least once this session and resets the
   *  silent-retry budget — this is what lets a later reconnect failure retry
   *  quietly rather than showing an error banner. */
  markMcpSucceeded(): void {
    this.mcpEverSucceeded = true;
    this.mcpSetupRetries = 0;
    if (this.mcpRetryTimer) {
      clearTimeout(this.mcpRetryTimer);
      this.mcpRetryTimer = null;
    }
  }

  /** Decide how to handle an mcp_setup_error. If MCP has already succeeded once
   *  this session, the failure is treated as a transient reconnect re-setup:
   *  we re-send setup_mcp_for_site with exponential backoff and return true so
   *  the caller SUPPRESSES the error banner. A first-ever failure (MCP never
   *  succeeded) is a genuine misconfiguration — return false so the banner
   *  shows. The retry budget persists across reconnect churn (only reset by a
   *  real success) so a persistently failing re-setup still surfaces once the
   *  budget is exhausted. */
  retryMcpSetupSilently(): boolean {
    const MAX_MCP_RETRIES = 3;
    if (!this.mcpEverSucceeded || this.mcpSetupRetries >= MAX_MCP_RETRIES) {
      this.mcpSetupRetries = 0;
      return false;
    }
    this.mcpSetupRetries++;
    const delay = Math.min(1000 * Math.pow(2, this.mcpSetupRetries - 1), 8000);
    if (this.mcpRetryTimer) clearTimeout(this.mcpRetryTimer);
    this.mcpRetryTimer = setTimeout(() => {
      this.mcpRetryTimer = null;
      // resetMcpSetup() clears the pending latch so setupMcp() actually re-sends.
      this.resetMcpSetup();
      this.setupMcp();
    }, delay);
    return true;
  }

  on<T extends WSMessage = WSMessage>(
    type: WSMessageType | '*',
    handler: MessageHandler<T>
  ): () => void {
    if (!this.messageHandlers.has(type)) {
      this.messageHandlers.set(type, new Set());
    }
    this.messageHandlers.get(type)!.add(handler as MessageHandler);

    return () => {
      this.messageHandlers.get(type)?.delete(handler as MessageHandler);
    };
  }

  onConnect(handler: ConnectionHandler): () => void {
    this.connectionHandlers.add(handler);
    return () => this.connectionHandlers.delete(handler);
  }

  onDisconnect(handler: ConnectionHandler): () => void {
    this.disconnectionHandlers.add(handler);
    return () => this.disconnectionHandlers.delete(handler);
  }

  onError(handler: ErrorHandler): () => void {
    this.errorHandlers.add(handler);
    return () => this.errorHandlers.delete(handler);
  }

  setConversationId(id: string | null): void {
    // Just update the local conversation ID — no WebSocket reconnection needed.
    // The prompt message already includes conversationId, so the backend
    // knows which conversation each message belongs to.
    // Reconnecting was killing in-progress Claude processes on tab switch.
    this.currentConversationId = id;
  }

  // S10: removed the dead private reconnectWithConversation() method — it had
  // no callers (setConversationId no longer reconnects).

  get conversationId(): string | null {
    return this.currentConversationId;
  }

  get isConnected(): boolean {
    return this.ws?.readyState === WebSocket.OPEN;
  }

  get state(): 'connecting' | 'connected' | 'disconnected' {
    switch (this.ws?.readyState) {
      case WebSocket.CONNECTING:
        return 'connecting';
      case WebSocket.OPEN:
        return 'connected';
      default:
        return 'disconnected';
    }
  }

  destroy(): void {
    this.isDestroyed = true;
    this.detachLifecycleListeners();
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    this.disconnect();
    this.messageHandlers.clear();
    this.connectionHandlers.clear();
    this.disconnectionHandlers.clear();
    this.errorHandlers.clear();
    this.seenMessages.clear();
    this.processedToolKeys.clear();
    this.flushHandlers.clear();
    // S3: drop any buffered outbound messages on teardown.
    this.outboundQueue = [];
    this.unconfirmed = [];
  }

  // Private methods

  private authenticate(conversationId?: string): void {
    const authMessage: AuthMessage = {
      type: 'auth',
      token: this.currentToken(),
      conversationId,
      // The page config carries '1' / '0' (a string), which the backend would read as
      // "not false" = consent. isAnalyticsEnabled() is a real boolean and follows the
      // latest choice, also on a reconnect.
      analyticsConsent: isAnalyticsEnabled(),
    };
    this.send(authMessage);
  }

  /**
   * The freshest JWT we know of. `api.ts` patches `config.token` in place every
   * time it renews after a 401, so the live config wins over the snapshot this
   * service was constructed with — otherwise a socket that reconnects hours
   * later would keep re-sending the long-dead page-load token.
   */
  private currentToken(): string {
    const fromConfig = (window.wposConfig ?? window.wpchatNext)?.token;
    return fromConfig || this.options.token;
  }

  /** Expiry (ms epoch) claimed by a JWT, or null if it isn't decodable as one —
   *  in which case callers must assume it is still good rather than churning
   *  tokens on every connect. */
  private static jwtExpiresAt(token: string): number | null {
    try {
      const payloadPart = token.split('.')[1];
      if (!payloadPart) return null;
      const base64 = payloadPart.replace(/-/g, '+').replace(/_/g, '/');
      const padded = base64 + '='.repeat((4 - (base64.length % 4)) % 4);
      const payload = JSON.parse(atob(padded)) as { exp?: unknown };
      return typeof payload.exp === 'number' ? payload.exp * 1000 : null;
    } catch {
      return null;
    }
  }

  private isTokenStale(): boolean {
    const expiresAt = WebSocketService.jwtExpiresAt(this.currentToken());
    return expiresAt !== null && expiresAt - Date.now() < TOKEN_MIN_TTL_MS;
  }

  private shouldDeduplicate(message: WSMessage): boolean {
    if (message.type === 'stream_event') return false;

    const messageId = (message as Record<string, unknown>).messageId as string | undefined;

    if (message.type === 'tool_use' || message.type === 'tool_result') {
      if (!messageId) return false;

      const toolUseId = message.type === 'tool_use'
        ? ((message as Record<string, unknown>).tool as { id?: string })?.id
        : (message as Record<string, unknown>).toolId as string | undefined;

      if (!toolUseId) return false;

      const toolKey = `${messageId}-${toolUseId}`;
      if (this.processedToolKeys.has(toolKey)) return true;
      this.processedToolKeys.add(toolKey);
      // S5: FIFO-cap the Set so it cannot grow unbounded over a long session.
      // Set preserves insertion order, so the first key is the oldest.
      if (this.processedToolKeys.size > MAX_PROCESSED_TOOL_KEYS) {
        const oldest = this.processedToolKeys.values().next().value;
        if (oldest !== undefined) this.processedToolKeys.delete(oldest);
      }
      return false;
    }

    if (messageId) {
      if (this.seenMessages.has(messageId)) return true;
      this.seenMessages.set(messageId, Date.now());
      this.cleanupSeenMessages();
      return false;
    }

    return false;
  }

  private handleMessage(event: MessageEvent): void {
    try {
      const message = JSON.parse(event.data) as WSMessage;

      if (this.shouldDeduplicate(message)) return;
      if (message.type === 'error' && workspaceAdmissionStatus(message as { code?: string; message?: string; retryable?: boolean })?.retryable === false) this.suspendReconnect();

      if (message.type === 'conversation_created') {
        this.currentConversationId = (message as unknown as { conversationId: string }).conversationId;
      }

      // S3: flush anything queued while disconnected — now that the server
      // has actually authenticated this socket (see the onopen docstring for
      // why this moved off the raw 'open' event).
      if (message.type === 'connected') {
        // An open transport can still be refused temporarily while the server
        // prepares workspace storage. Reset backoff only after admission, or
        // repeated 1013 closes reconnect every second forever.
        this.reconnectCount = 0;
        this.serverReady = true;
        if (this.authStallTimer) { clearTimeout(this.authStallTimer); this.authStallTimer = null; }
        this.flushOutboundQueue();
      }

      this.deliver(message);
    } catch (error) {
      console.error('Failed to parse WebSocket message:', error);
    }
  }

  /** Requests that arrived while this socket was parked (nobody to show them). */
  private replayQueue: WSMessage[] = [];
  queueReplay(message: WSMessage): void { this.replayQueue.push(message); }
  dropReplay(match: (m: WSMessage) => boolean): void { this.replayQueue = this.replayQueue.filter((m) => !match(m)); }
  /** Hand the held requests to the handlers wired after the chat is reopened. */
  flushReplay(): void {
    const held = this.replayQueue;
    this.replayQueue = [];
    held.forEach((m) => this.deliver(m));
  }

  private deliver(message: WSMessage): void {
    this.messageHandlers.get(message.type)?.forEach((handler) => handler(message));
    this.messageHandlers.get('*')?.forEach((handler) => handler(message));
  }

  private startHeartbeat(): void {
    this.stopHeartbeat();
    this.heartbeatTimer = setInterval(() => {
      // Before the 'connected' ack a ping only earns a 'Not authenticated'
      // error; the auth-stall watchdog covers that window.
      if (this.ws?.readyState === WebSocket.OPEN && this.serverReady) {
        this.probe();
      }
    }, this.options.heartbeatInterval);
  }

  private stopHeartbeat(): void {
    if (this.heartbeatTimer) {
      clearInterval(this.heartbeatTimer);
      this.heartbeatTimer = null;
    }
  }

  private clearConnectionTimer(): void {
    if (this.connectionTimer) {
      clearTimeout(this.connectionTimer);
      this.connectionTimer = null;
    }
  }

  /* Frames written to a socket that closed (or was found dead) before anything
     answered may never have reached the server: put them back in front of
     anything queued since, so the next authenticated socket replays them in
     their original order. Prompts carry a clientMessageId, so a backend that
     did receive one acknowledges the replay instead of running it twice. */
  private requeueUnconfirmed(): void {
    if (this.unconfirmed.length === 0) return;
    this.outboundQueue = [...this.unconfirmed, ...this.outboundQueue];
    this.unconfirmed = [];
    this.capQueue();
  }

  private cleanup(): void {
    this.serverReady = false;
    if (this.livenessTimer) { clearTimeout(this.livenessTimer); this.livenessTimer = null; }
    if (this.authStallTimer) { clearTimeout(this.authStallTimer); this.authStallTimer = null; }
    this.stopHeartbeat();
    this.clearConnectionTimer();
    // S4: reset the MCP-setup latch on disconnect. Otherwise a disconnect that
    // happens mid-setup leaves mcpSetupPending=true forever, wedging every
    // future setupMcp() call (they early-return on the stale flag).
    this.mcpSetupPending = false;
    // Cancel any pending silent MCP retry — the reconnect's 'connected' handler
    // re-runs setupMcp() anyway. The retry budget (mcpSetupRetries) is preserved
    // so a re-setup that keeps failing across reconnects eventually surfaces.
    if (this.mcpRetryTimer) {
      clearTimeout(this.mcpRetryTimer);
      this.mcpRetryTimer = null;
    }
  }

  private attemptReconnect(): void {
    if (this.isDestroyed) return;
    /* The license, not the network. Retrying cannot help and the attempts are
       not free: each one renews the connection token over REST first. */
    if (this.reconnectSuspended) {
      wsDebug('[WS-DEBUG] attemptReconnect skipped — reconnect suspended (license)');
      return;
    }

    this.reconnectCount++;
    wsDebug('[WS-DEBUG] attemptReconnect #' + this.reconnectCount);
    // Reconnect INDEFINITELY (no hard attempt cap): this is a long-lived chat
    // socket and a backend restart/deploy can take well over a minute — giving
    // up permanently would strand the user until a manual page reload. Instead
    // we use exponential backoff capped at 15s plus jitter (S1), which prevents
    // both tight-loop hammering and a reconnect stampede after a server restart.
    // The exponent is bounded so it can't overflow over very long uptimes.
    const baseDelay = Math.min(
      this.options.reconnectDelay * Math.pow(2, Math.min(this.reconnectCount - 1, 8)),
      15000
    );
    // S1: add randomized jitter (up to +30% of the base delay) so many clients
    // reconnecting after a server restart don't stampede in lockstep.
    const delay = baseDelay + Math.random() * baseDelay * 0.3;

    if (this.reconnectTimer) clearTimeout(this.reconnectTimer);
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      if (!this.isDestroyed) {
        this.connect(this.currentConversationId || undefined).catch((error) => {
          if (WS_DEBUG) console.error('Reconnection failed:', error);
        });
      }
    }, delay);
  }

  private cleanupSeenMessages(): void {
    const now = Date.now();
    const maxAge = 60000;

    for (const [id, timestamp] of this.seenMessages) {
      if (now - timestamp > maxAge) {
        this.seenMessages.delete(id);
      }
    }
  }
}

// Singleton instance factory
let instance: WebSocketService | null = null;

export function getWebSocketService(options?: WebSocketServiceOptions): WebSocketService {
  if (!instance && options) {
    instance = new WebSocketService(options);
  }
  if (!instance) {
    throw new Error('WebSocket service not initialized. Call with options first.');
  }
  return instance;
}

export function destroyWebSocketService(): void {
  if (instance) {
    instance.destroy();
    instance = null;
  }
}

/** Hand the current socket off to the background and clear the singleton, so
 *  the next getWebSocketService(options) opens a separate session (its own
 *  process and agent). The parked socket stays open with no listeners: its run
 *  keeps going on the backend and is persisted with its conversation. */
const parkedSockets = new Map<string, { ws: WebSocketService; offs: Array<() => void>; finished: boolean }>();
export function hasParkedWebSocket(conversationId: string): boolean {
  const entry = parkedSockets.get(conversationId);
  return !!entry && !entry.finished && entry.ws.isConnected;
}

/** Bring a still-running parked socket back as the live one (its chat is
 *  reopened). Drops the sidebar-only listeners; the caller wires the real ones. */
export function takeParkedWebSocketService(conversationId: string): boolean {
  const entry = parkedSockets.get(conversationId);
  if (!entry || entry.finished) return false;
  entry.offs.forEach((off) => off());
  parkedSockets.delete(conversationId);
  instance = entry.ws;
  return true;
}

/** Stop and drop a parked socket whose chat was deleted, so its run doesn't
 *  keep going (and keep its sidebar "working" marker) for a chat that is gone. */
export function discardParkedWebSocketService(conversationId: string): void {
  const entry = parkedSockets.get(conversationId);
  if (!entry) return;
  parkedSockets.delete(conversationId);
  entry.offs.forEach((off) => off());
  entry.finished = true;
  try { entry.ws.abort(); } catch { /* socket already closed */ }
  entry.ws.destroy();
}

export function parkWebSocketService(conversationId: string | null, onSignal?: (kind: 'question' | 'done' | 'running' | 'stopped' | 'error', id: string) => void, autoAllow?: () => boolean, onPreviewEvent?: (message: WSMessage, id: string) => void): void {
  if (!instance) return;
  const parked = instance;
  instance = null;
  // A brand-new chat has no id until the backend creates its conversation; park
  // it under a placeholder and re-key when that arrives.
  let key = conversationId ?? `pending:${Date.now()}`;
  const entry = { ws: parked, offs: [] as Array<() => void>, finished: false };
  parkedSockets.set(key, entry);
  // Keep preview-producing events scoped to the socket's own conversation.
  // Register before the completion signal, so its preview is ready on reopen.
  for (const type of ['tool_use', 'tool_result', 'result'] as const) {
    entry.offs.push(parked.on(type, (message) => onPreviewEvent?.(message, key)));
  }
  entry.offs.push(parked.on('conversation_created', (m) => {
    const id = (m as { conversationId?: string }).conversationId;
    if (!id || id === key) return;
    parkedSockets.delete(key);
    key = id;
    parkedSockets.set(key, entry);
    onSignal?.('running', id);
  }));
  // The only listeners a parked socket keeps: tell the sidebar when its chat
  // asks a question or finishes.
  /* A turn that ENDS by asking is waiting for the user, not done: a question
     tool seen this turn, or a closing message that is an ask block / numbered
     question (headless CLI mode). Otherwise the hand would flip to "done". */
  let asked = false;
  let streamText = '';
  entry.offs.push(parked.on('stream_event', (m) => {
    const ev = (m as { event?: { type?: string; content_block?: { type?: string; name?: string }; delta?: { type?: string; text?: string } } }).event;
    if (!ev) return;
    if (ev.type === 'message_start') streamText = '';
    else if (ev.type === 'content_block_start' && ev.content_block?.type === 'tool_use'
      && (ev.content_block.name === 'AskUserQuestion' || ev.content_block.name === 'select_widget_revision')) {
      asked = true;
      onSignal?.('question', key);
    } else if (ev.type === 'content_block_delta' && ev.delta?.type === 'text_delta' && typeof ev.delta.text === 'string') {
      streamText += ev.delta.text;
    }
  }));
  entry.offs.push(parked.on('result', (m) => {
    if (entry.finished) return;
    entry.finished = true;
    const text = (m as { content?: string }).content;
    onSignal?.(asked || extractAskBlock(text) || extractNumberedQuestion(text) || extractAskBlock(streamText) || extractNumberedQuestion(streamText) ? 'question' : 'done', key);
  }));
  entry.offs.push(parked.on('error', (m) => {
    const message = (m as { message?: string }).message;
    if (typeof message === 'string' && (/unknown message type/i.test(message) || /^not authenticated$/i.test(message.trim()))) return;
    entry.finished = true;
    onSignal?.('error', key);
  }));
  entry.offs.push(parked.on('tool_use', (m) => {
    const tool = (m as { tool?: { name?: string; status?: string } }).tool;
    if (tool?.name === 'AskUserQuestion' && (tool.status === 'running' || tool.status === 'pending' || tool.status === 'permission_required')) {
      asked = true;
      onSignal?.('question', key);
    }
  }));
  // A tool asking permission while parked used to go unanswered, so the run sat
  // there until the backend timed out. Answer it when auto-allow is on; otherwise
  // hold it for the chat's return and flag the sidebar.
  entry.offs.push(parked.on('permission_request', (m) => {
    const req = m as unknown as { requestId: string; gate?: unknown };
    if (autoAllow?.() && !req.gate) { parked.sendPermissionResponse(req.requestId, true); return; }
    parked.queueReplay(m);
    onSignal?.('question', key);
  }));
  entry.offs.push(parked.on('permission_expired', (m) => {
    const id = (m as unknown as { requestId?: string }).requestId;
    parked.dropReplay((q) => q.type === 'permission_request' && (q as unknown as { requestId?: string }).requestId === id);
  }));
  // The run ended without a result (error, dropped socket, backend restart):
  // clear its "working" marker instead of leaving it spinning for good.
  entry.offs.push(parked.on('process_end', () => { if (!entry.finished) { entry.finished = true; onSignal?.('stopped', key); } }));
  // Kept in `offs` so reopening the chat drops it: otherwise a later reconnect of
  // the (live again) socket would report a running chat as stopped.
  entry.offs.push(parked.onDisconnect(() => {
    if (!entry.finished) { entry.finished = true; onSignal?.('stopped', key); }
    if (parkedSockets.get(key) === entry) parkedSockets.delete(key);
  }));
}
