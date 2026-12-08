/**
 * Pins the connection-token lifecycle of WebSocketService.
 *
 * The bug this suite guards (Atif, QA: "site is already connected and then out
 * of nowhere it shows 'Time to reconnect / your license key was removed'"):
 * `wposConfig.token` is a JWT minted when the admin page renders and it
 * dies after ~15 minutes, while a chat tab stays open for hours. Every
 * reconnect after that window — laptop sleep, backend deploy, dropped wifi —
 * used to re-send the SAME dead token, the backend answered `auth_error`, and
 * ChatContext read that as "the license was revoked" and dropped a perfectly
 * licensed site onto the license-onboarding screen.
 *
 * So the socket now mints a fresh token BEFORE a handshake it knows would fail,
 * and always authenticates with the freshest token it has rather than the
 * snapshot it was constructed with.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const refreshConnectionToken = vi.fn<(force?: boolean) => Promise<string | null>>();

vi.mock('@/services/api', () => ({
  refreshConnectionToken: (force?: boolean) => refreshConnectionToken(force),
}));

import { WebSocketService } from '@/services/websocket';

/** Base64url-encode without padding, the way a real JWT does. */
const b64url = (value: string): string =>
  btoa(value).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/** A structurally real JWT whose `exp` is `secondsFromNow` away. */
const jwt = (secondsFromNow: number, marker = 'x'): string =>
  `${b64url(JSON.stringify({ alg: 'HS256', typ: 'JWT' }))}.` +
  `${b64url(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + secondsFromNow, marker }))}.` +
  'signature';

/* ── Fake WebSocket ───────────────────────────────────────────────────────
   Never opens by itself; each test drives onopen so the auth frame is emitted
   deterministically. `sent` is every frame the service wrote. */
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

  /** Simulate the server accepting the connection. */
  open(): void {
    this.readyState = FakeWebSocket.OPEN;
    this.onopen?.({});
  }

  authFrame(): { type: string; token: string } | undefined {
    return this.sent.map((raw) => JSON.parse(raw)).find((m) => m.type === 'auth');
  }
}

const lastSocket = (): FakeWebSocket =>
  FakeWebSocket.instances[FakeWebSocket.instances.length - 1];

/** Let the pre-handshake token renewal (a promise chain) settle. */
const flush = async (): Promise<void> => {
  await Promise.resolve();
  await Promise.resolve();
  await Promise.resolve();
};

beforeEach(() => {
  FakeWebSocket.instances = [];
  refreshConnectionToken.mockReset();
  vi.stubGlobal('WebSocket', FakeWebSocket);
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: '',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('connecting with a token that is still good', () => {
  it('opens immediately and authenticates with it — no needless mint', async () => {
    const token = jwt(15 * 60, 'fresh');
    (window as unknown as Record<string, any>).wposConfig.token = token;
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token });

    ws.connect().catch(() => undefined);
    await flush();

    expect(refreshConnectionToken, 'a live token is not re-minted').not.toHaveBeenCalled();
    expect(FakeWebSocket.instances, 'the socket opens on the same tick').toHaveLength(1);

    lastSocket().open();
    expect(lastSocket().authFrame()?.token).toBe(token);
  });
});

describe('connecting after the page-load token has expired', () => {
  it('mints a fresh token BEFORE opening the socket and authenticates with it', async () => {
    const dead = jwt(-60, 'dead');
    const fresh = jwt(15 * 60, 'fresh');
    (window as unknown as Record<string, any>).wposConfig.token = dead;
    refreshConnectionToken.mockResolvedValue(fresh);

    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: dead });
    ws.connect().catch(() => undefined);

    expect(FakeWebSocket.instances, 'no handshake is attempted with a dead token').toHaveLength(0);
    await flush();

    expect(refreshConnectionToken).toHaveBeenCalledTimes(1);
    expect(FakeWebSocket.instances, 'the socket opens once the token is renewed').toHaveLength(1);

    lastSocket().open();
    expect(lastSocket().authFrame()?.token, 'the handshake carries the NEW token').toBe(fresh);
  });

  it('treats a token inside its final minute as already expired', async () => {
    const nearlyDead = jwt(30, 'nearly');
    (window as unknown as Record<string, any>).wposConfig.token = nearlyDead;
    refreshConnectionToken.mockResolvedValue(jwt(15 * 60, 'fresh'));

    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: nearlyDead });
    ws.connect().catch(() => undefined);
    await flush();

    expect(refreshConnectionToken, 'renewed before it can die mid-handshake').toHaveBeenCalledTimes(1);
  });

  it('still opens the socket when the mint fails — the server gets the last word', async () => {
    const dead = jwt(-60, 'dead');
    (window as unknown as Record<string, any>).wposConfig.token = dead;
    refreshConnectionToken.mockResolvedValue(null);

    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: dead });
    ws.connect().catch(() => undefined);
    await flush();

    expect(FakeWebSocket.instances, 'a failed mint must not leave the user unconnected').toHaveLength(1);
    lastSocket().open();
    expect(lastSocket().authFrame()?.token).toBe(dead);
  });

  it('does not mint for an opaque (non-JWT) token — unknown expiry is not "expired"', async () => {
    (window as unknown as Record<string, any>).wposConfig.token = 'opaque-token';
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 'opaque-token' });

    ws.connect().catch(() => undefined);
    await flush();

    expect(refreshConnectionToken).not.toHaveBeenCalled();
    expect(FakeWebSocket.instances).toHaveLength(1);
  });
});

describe('a token renewed elsewhere in the app', () => {
  it('is picked up by the next handshake instead of the constructor snapshot', async () => {
    const atMount = jwt(15 * 60, 'mount');
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: atMount });

    // api.ts patches the live config in place when an HTTP 401 forces a refresh.
    const refreshed = jwt(15 * 60, 'refreshed');
    (window as unknown as Record<string, any>).wposConfig.token = refreshed;

    ws.connect().catch(() => undefined);
    await flush();
    lastSocket().open();

    expect(lastSocket().authFrame()?.token).toBe(refreshed);
  });

  it('setToken() feeds both the socket and the shared config', () => {
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: jwt(60, 'old') });
    const next = jwt(15 * 60, 'next');

    ws.setToken(next);

    expect((window as unknown as Record<string, any>).wposConfig.token).toBe(next);
  });
});

describe('renewToken()', () => {
  it('forces past the PHP token cache when asked, and adopts what it gets', async () => {
    const fresh = jwt(15 * 60, 'forced');
    refreshConnectionToken.mockResolvedValue(fresh);
    const ws = new WebSocketService({ url: 'ws://localhost/ws', token: jwt(-60, 'dead') });

    await expect(ws.renewToken(true)).resolves.toBe(fresh);
    expect(refreshConnectionToken, 'a REJECTED token needs an uncached mint').toHaveBeenCalledWith(true);
    expect((window as unknown as Record<string, any>).wposConfig.token).toBe(fresh);
  });
});
