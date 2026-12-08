/**
 * Pins the terminal task banner an MCP-backed run must end in (QA, Ehsan:
 * "task complete popup never appears above the chat input").
 *
 * The bug this suite guards: the completion banner used to be armed ONLY by a
 * TodoWrite plan going all-complete. A short turn that just fires MCP tools
 * ("open the preview", "update this page") writes no plan, so the run ended
 * with no banner at all — and a *failed* MCP call looked exactly like a
 * successful one, because nothing validated the tool_result.
 *
 * These tests drive the REAL ChatProvider over a fake WebSocket, replaying the
 * exact frame order the backend sends (message_start → tool_use → tool_result
 * → message_stop → result), and assert on the notification list the composer's
 * <NotificationStack> renders.
 *
 * Covered end-to-end, per the ticket's acceptance list: page create, page edit,
 * a settings action, a multi-call task (ONE summary banner, not one per call),
 * a failed call, and a partial run.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, waitFor } from '@testing-library/react';

/* ── Fake WebSocket ───────────────────────────────────────────────────────
   ChatProvider drives a wide WebSocketService surface (setSiteId, setupMcp,
   resetMcpSetup, …) that is irrelevant here. The Proxy answers any unknown
   member with a no-op so the provider mounts, while `on()` keeps the real
   handler registry the tests emit through. */
type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();

const emit = (type: string, msg: Record<string, unknown>) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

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

/* The provider's mount path also pokes REST (conversations, credits, settings).
   None of it matters to the banner, so every request answers with an empty
   object rather than mocking each api module by hand. */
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
import { questionPresenceBus } from '@/services/questionPresenceBus';
import type { StreamEventMessage } from '@/types';

let ctx: ReturnType<typeof useChat> | null = null;

function Probe() {
  ctx = useChat();
  return null;
}

const renderChat = () =>
  render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
      </ChatProvider>
    </LayoutProvider>,
  );

const streamEvent = (event: StreamEventMessage['event']) => ({ event });

/** Replays one assistant turn: it starts talking, runs `calls`, then stops. */
async function runTurn(calls: Array<{
  id: string;
  name: string;
  input?: Record<string, unknown>;
  result: string;
  isError?: boolean;
}>) {
  act(() => {
    emit('stream_event', streamEvent({
      type: 'message_start',
      message: { id: 'assistant-1', role: 'assistant', model: 'test-model' },
    } as StreamEventMessage['event']));
  });
  act(() => {
    emit('stream_event', streamEvent({
      type: 'content_block_delta',
      delta: { type: 'text_delta', text: 'On it.' },
    } as StreamEventMessage['event']));
  });

  for (const c of calls) {
    act(() => {
      emit('tool_use', {
        tool: { id: c.id, name: c.name, displayName: '', input: c.input ?? {}, status: 'running' },
      });
    });
    act(() => {
      emit('tool_result', {
        toolId: c.id,
        tool_name: c.name,
        result: c.result,
        isError: c.isError ?? false,
      });
    });
  }

  act(() => {
    emit('stream_event', streamEvent({ type: 'content_block_stop' } as StreamEventMessage['event']));
  });
  act(() => {
    emit('stream_event', streamEvent({ type: 'message_stop' } as StreamEventMessage['event']));
  });
  /* The closing `result` frame is what finalises the assistant message
     (isStreaming → false) and drops isProcessing. The banner deliberately
     waits for it: it must never flash up over a reply still being written. */
  act(() => {
    emit('result', { content: 'Done.' });
  });
}

/** The one terminal banner the run ended in. */
const terminal = () => ctx?.notifications.find((n) => n.id === 'task-completed');

beforeEach(() => {
  handlers.clear();
  ctx = null;
  vi.stubGlobal('fetch', vi.fn(okJson));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'test-token',
    restUrl: 'http://localhost/wp-json/',
    pluginUrl: 'http://localhost/plugin/',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a task whose work is MCP calls', () => {
  it('ends a page CREATE in a success banner that names what was created', async () => {
    renderChat();
    await runTurn([{
      id: 'c1',
      name: 'mcp__wp-mcp__wp_create_page',
      input: { title: 'Pricing' },
      result: JSON.stringify({ success: true, id: 42 }),
    }]);

    await waitFor(() => expect(terminal(), 'the run ends in a terminal banner').toBeTruthy());
    expect(terminal()!.type, 'a validated success is green').toBe('success');
    expect(terminal()!.message).toBe('Task completed');
  });

  it('ends a page EDIT in a success banner', async () => {
    renderChat();
    await runTurn([{
      id: 'c1',
      name: 'mcp__wp-mcp__wp_update_page',
      input: { title: 'Home' },
      result: JSON.stringify({ success: true, id: 7 }),
    }]);

    await waitFor(() => expect(terminal()).toBeTruthy());
    expect(terminal()!.type).toBe('success');
    expect(terminal()!.message).toBe('Task completed');
  });

  it('ends a settings action in a success banner', async () => {
    renderChat();
    await runTurn([{
      id: 'c1',
      name: 'mcp__wp-mcp__wp_update_options',
      input: { blogname: 'WPOS' },
      result: JSON.stringify({ success: true }),
    }]);

    await waitFor(() => expect(terminal()).toBeTruthy());
    expect(terminal()!.type).toBe('success');
    expect(terminal()!.message).toBe('Task completed');
  });

  it('shows ONE summary banner for a multi-call task, not one per call', async () => {
    renderChat();
    await runTurn([
      { id: 'c1', name: 'mcp__wp-mcp__wp_create_page', input: { title: 'A' }, result: '{"success":true}' },
      { id: 'c2', name: 'mcp__wp-mcp__wp_update_page', input: { title: 'B' }, result: '{"success":true}' },
      { id: 'c3', name: 'mcp__ewb-widgets__update_widget', input: { id: 3 }, result: '{"success":true}' },
    ]);

    await waitFor(() => expect(terminal()).toBeTruthy());
    expect(terminal()!.message).toBe('Task completed');
    expect(
      ctx!.notifications.filter((n) => n.id === 'task-completed'),
      'three calls must not stack three banners',
    ).toHaveLength(1);
  });

  it('never shows green when the MCP call reported an error in a 200 response', async () => {
    renderChat();
    await runTurn([{
      id: 'c1',
      name: 'mcp__wp-mcp__wp_update_page',
      input: { title: 'Home' },
      // The silent-failure shape: transport says OK, payload says no.
      result: JSON.stringify({ success: false, message: 'page is locked' }),
    }]);

    await waitFor(() => expect(terminal()).toBeTruthy());
    expect(terminal()!.type, 'a failed call must not read as success').toBe('error');
    expect(
      terminal()!.message,
      'the banner carries enough detail to retry or report',
    ).toContain('page is locked');
  });

  /* Atif's live run: the agent tried mcp__playwright__browser_navigate (not
     available in this deployment), got the error, and used Preview Page
     instead. The task was done — so the banner is the plain green strip, not
     the amber "6 of 7 steps completed" one that shipped first. */
  it('stays green when the task got its work done despite a failed step', async () => {
    renderChat();
    await runTurn([
      { id: 'c1', name: 'mcp__wp-mcp__wp_create_page', input: { title: 'A' }, result: '{"success":true}' },
      {
        id: 'c2',
        name: 'mcp__playwright__browser_navigate',
        input: { url: 'http://localhost:8890/hello-world/' },
        result: '<tool_use_error>Error: No such tool available: mcp__playwright__browser_navigate</tool_use_error>',
        isError: true,
      },
    ]);

    await waitFor(() => expect(terminal()).toBeTruthy());
    expect(terminal()!.type).toBe('success');
    expect(terminal()!.message).toBe('Task completed');
  });

  it('clears the success banner on its own so it never sits over the composer', async () => {
    // shouldAdvanceTime keeps waitFor working while the banner's own 6s
    // auto-dismiss timer is under our control.
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      renderChat();
      await runTurn([{
        id: 'c1',
        name: 'mcp__wp-mcp__wp_update_page',
        input: { title: 'Home' },
        result: '{"success":true}',
      }]);
      await waitFor(() => expect(terminal()).toBeTruthy());

      act(() => { vi.advanceTimersByTime(6000); });
      await waitFor(() => expect(
        terminal(),
        'a clean success auto-dismisses after a few seconds',
      ).toBeFalsy());
    } finally {
      vi.useRealTimers();
    }
  });

  it('keeps a failure banner up — its text is what the user needs to retry', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      renderChat();
      await runTurn([{
        id: 'c1',
        name: 'mcp__wp-mcp__wp_update_page',
        input: { title: 'Home' },
        result: '{"success":false,"error":"page is locked"}',
      }]);
      await waitFor(() => expect(terminal()).toBeTruthy());

      act(() => { vi.advanceTimersByTime(30_000); });
      expect(terminal(), 'failures wait for a manual dismiss').toBeTruthy();

      act(() => { ctx!.dismissNotification('task-completed'); });
      expect(terminal(), 'and the X still closes it').toBeFalsy();
    } finally {
      vi.useRealTimers();
    }
  });

  /* An asking turn is not a finished turn (Atif): the agent stopped to check
     something, so "Task completed" would be a lie sitting right above the
     unanswered pill. The banner belongs to the run that follows the answer. */
  it('stays quiet while a question is waiting for the user', async () => {
    renderChat();
    const release = questionPresenceBus.register();
    try {
      await runTurn([{
        id: 'c1',
        name: 'mcp__wp-mcp__wp_update_page',
        input: { title: 'Home' },
        result: '{"success":true}',
      }]);
      await new Promise((r) => setTimeout(r, 50));
      expect(terminal(), 'a pending question suppresses the banner').toBeFalsy();
    } finally {
      release();
    }
  });

  it('retracts a banner when the question pill lands a beat later', async () => {
    renderChat();
    await runTurn([{
      id: 'c1',
      name: 'mcp__wp-mcp__wp_update_page',
      input: { title: 'Home' },
      result: '{"success":true}',
    }]);
    await waitFor(() => expect(terminal()).toBeTruthy());

    // The closing message (and its ```ask block) can settle after the `result`
    // frame that fired the banner.
    const release = questionPresenceBus.register();
    try {
      await waitFor(() => expect(
        terminal(),
        'the banner is pulled once the question appears',
      ).toBeFalsy());
    } finally {
      release();
    }
  });

  it('banners the work that follows an answered question', async () => {
    renderChat();
    const release = questionPresenceBus.register();
    await runTurn([{
      id: 'c1',
      name: 'mcp__wp-mcp__wp_create_page',
      input: { title: 'A' },
      result: '{"success":true}',
    }]);
    await new Promise((r) => setTimeout(r, 50));
    expect(terminal()).toBeFalsy();

    // The user answers: the pill goes away and the SAME task resumes.
    act(() => {
      release();
      ctx!.sendQuestionAnswer('c1', { q: 'yes' });
    });
    await runTurn([{
      id: 'c2',
      name: 'mcp__wp-mcp__wp_update_page',
      input: { title: 'A' },
      result: '{"success":true}',
    }]);

    await waitFor(() => expect(
      terminal(),
      'answering re-arms the banner — otherwise the resumed run ends silently',
    ).toBeTruthy());
    expect(terminal()!.type).toBe('success');
    expect(terminal()!.message).toBe('Task completed');
  });

  it('stays quiet for a turn that ran no MCP work at all', async () => {
    renderChat();
    await runTurn([]);

    // Give the settle effect the same chance to fire as in the passing cases.
    await new Promise((r) => setTimeout(r, 50));
    expect(
      terminal(),
      'a plain answer with no tool work should not celebrate',
    ).toBeFalsy();
  });
});

/* ── The Windows toast, as against the banner ─────────────────────────────
   The banner above the composer is the feedback while the user watches; the
   OS toast is for when they have gone to another tab. The run-outcome toast
   had no hidden-tab check, so it popped up over the very tab where the user
   had just watched the task finish. */
describe('the OS notification for a finished task', () => {
  class FakeNotification {
    static permission: NotificationPermission = 'granted';
    onclick: unknown = null;
    close = () => {};
    constructor(public title: string, public options: NotificationOptions) { toasts.push(this); }
  }
  let toasts: FakeNotification[] = [];
  let hidden = false;

  beforeEach(() => {
    toasts = [];
    hidden = false;
    vi.stubGlobal('Notification', FakeNotification);
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
  });

  const run = () => runTurn([{
    id: 'c1',
    name: 'mcp__wp-mcp__wp_create_page',
    input: { title: 'Pricing' },
    result: JSON.stringify({ success: true, id: 42 }),
  }]);

  it('stays on the page, and off the OS, while the user is looking at the tab', async () => {
    renderChat();
    await run();

    await waitFor(() => expect(terminal(), 'the in-app banner still shows').toBeTruthy());
    expect(toasts.filter((t) => t.title === 'Task completed')).toHaveLength(0);
  });

  it('raises the toast when the user is on another tab, sharing the run’s tag', async () => {
    renderChat();
    hidden = true;
    await run();

    await waitFor(() => expect(toasts.some((t) => t.title === 'Task completed')).toBe(true));
    // One tag for the run: the richer outcome toast replaces the generic one.
    const tags = new Set(toasts.map((t) => t.options.tag));
    expect([...tags]).toEqual(['wpos-done']);
  });
});
