/**
 * QA ST-01: with Settings → "Auto plan" ON, a new task asking for three linked
 * draft pages started building at once, with no plan and no approval step.
 *
 * The toggle was bound to autoAllowTools, the flag that AUTO-APPROVES
 * permission prompts, so turning it on did the opposite of its label and
 * nothing about planning reached the backend. It is its own setting now, and
 * every prompt carries it — including the first message of a new chat, which
 * has no conversationId yet. The backend gates writes on it
 * (backend tests/unit/autoPlanGate.test.js).
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/services/api', () => ({
  refreshConnectionToken: () => Promise.resolve(null),
}));

import { WebSocketService } from '@/services/websocket';
import { migrateAutoPlan, readAutoPlan, writeAutoPlan } from '@/utils/autoPlan';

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
  constructor(public url: string) { FakeWebSocket.instances.push(this); }
  send(data: string): void { this.sent.push(data); }
  close(): void { this.readyState = FakeWebSocket.CLOSED; }
  open(): void { this.readyState = FakeWebSocket.OPEN; this.onopen?.({}); }
  serverAuthenticates(): void {
    this.onmessage?.({ data: JSON.stringify({ type: 'connected', sessionId: 's', userId: 'u' }) });
  }
  prompts(): Array<Record<string, unknown>> {
    return this.sent.map((raw) => JSON.parse(raw)).filter((m) => m.type === 'prompt');
  }
}

const flush = async (): Promise<void> => { for (let i = 0; i < 3; i++) await Promise.resolve(); };

async function openSocket(): Promise<{ ws: WebSocketService; socket: FakeWebSocket }> {
  const ws = new WebSocketService({ url: 'ws://localhost/ws', token: 't' });
  ws.connect();
  await flush();
  const socket = FakeWebSocket.instances[FakeWebSocket.instances.length - 1];
  socket.open();
  socket.serverAuthenticates();
  await flush();
  return { ws, socket };
}

const ASK = 'Create 3 linked draft pages for my cafe: Home, About, Contact.';

beforeEach(() => {
  FakeWebSocket.instances = [];
  vi.stubGlobal('WebSocket', FakeWebSocket);
  localStorage.clear();
  (window as unknown as Record<string, unknown>).wposConfig = { wsUrl: 'ws://localhost/ws', token: 't' };
});

afterEach(() => {
  vi.unstubAllGlobals();
  localStorage.clear();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('Auto plan rides every prompt (ST-01)', () => {
  it('ON: the first message of a NEW chat carries autoPlan: true', async () => {
    writeAutoPlan(true);
    const { ws, socket } = await openSocket();
    ws.sendPrompt(ASK);
    const [frame] = socket.prompts();
    expect(frame.conversationId).toBeUndefined(); // a new task
    expect(frame.autoPlan).toBe(true);
  });

  it('OFF: the flag is omitted', async () => {
    writeAutoPlan(false);
    const { ws, socket } = await openSocket();
    ws.sendPrompt(ASK);
    expect(socket.prompts()[0]).not.toHaveProperty('autoPlan');
  });

  it('a flip applies to the very next prompt', async () => {
    const { ws, socket } = await openSocket();
    ws.sendPrompt('one');
    writeAutoPlan(true);
    ws.sendPrompt('two');
    const [a, b] = socket.prompts();
    expect(a).not.toHaveProperty('autoPlan');
    expect(b.autoPlan).toBe(true);
  });

  it('is its own setting, not auto-approve: auto-approving tools never turns it into a plan bypass', () => {
    writeAutoPlan(true);
    localStorage.setItem('wpchat_auto_allow_tools', 'false');
    expect(readAutoPlan()).toBe(true);
    writeAutoPlan(false);
    localStorage.setItem('wpchat_auto_allow_tools', 'true');
    expect(readAutoPlan()).toBe(false);
  });

  it('a legacy auto-approve ON never becomes Auto plan ON (migrated once, as OFF)', () => {
    localStorage.setItem('wpchat_auto_allow_tools', 'true');
    expect(readAutoPlan()).toBe(false);
    expect(localStorage.getItem('wpchat_auto_plan')).toBe('false');
  });

  it('"Allow all" on a fresh install does not put autoPlan on the next prompt', async () => {
    const { ws, socket } = await openSocket();
    ws.sendPrompt('one'); // Auto plan was read (and migrated) before the click
    migrateAutoPlan(); // what setAutoAllowTools(true) does first
    localStorage.setItem('wpchat_auto_allow_tools', 'true');
    ws.sendPrompt('two');
    const [a, b] = socket.prompts();
    expect(a).not.toHaveProperty('autoPlan');
    expect(b).not.toHaveProperty('autoPlan');
  });
});
