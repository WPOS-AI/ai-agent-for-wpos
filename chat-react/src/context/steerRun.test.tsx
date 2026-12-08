/**
 * Pins mid-run steering (kanban #1290, part A).
 *
 * A message typed while the agent is working must reach the RUNNING turn and
 * be treated as an extra instruction — not stored for the next turn, and not
 * achieved by stopping and restarting the run.
 *
 * ── Why this file replaced a client-side queue ───────────────────────────
 * The first implementation queued these in the browser and flushed them at
 * the turn boundary, on the strength of an experiment that "proved" the CLI
 * could not inject mid-turn. That experiment was invalid: it instructed the
 * model "do not use any tools", and Claude Code delivers queued stdin input
 * at TOOL-USE boundaries — so it removed the only mechanism it was testing.
 *
 * Re-run against claude 2.1.223 with a tool-driven task, steering works:
 * "build homepage and product pages" plus three mid-run instructions ("red
 * theme", "comparison section", "WhatsApp button") completed as ONE run
 * (turns=9) with all three present in the output. Hence: send immediately,
 * let the CLI's stdin ordering do the sequencing.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, render, waitFor } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const sendPrompt = vi.fn();
const sendSteer = vi.fn();
const abort = vi.fn();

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
  sendPrompt,
  sendSteer,
  abort,
  setModel: vi.fn(),
  setRuntimeSelection: vi.fn(() => true),
  getRuntimeSelection: vi.fn(),
  cancelQueuedSteers: vi.fn(() => []),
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

const okJson = () =>
  Promise.resolve({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve({}),
    text: () => Promise.resolve('{}'),
  } as unknown as Response);

import { conversationsApi } from '@/services/api';
import { ChatProvider, useChat } from '@/context/ChatContext';
import { LayoutProvider, useLayout } from '@/context/LayoutContext';
import type { StreamEventMessage } from '@/types';

let ctx: ReturnType<typeof useChat> | null = null;
let layout: ReturnType<typeof useLayout>;
function Probe() {
  ctx = useChat();
  layout = useLayout();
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

/** Start a turn and leave it running. */
async function startRun(prompt: string) {
  await act(async () => { await ctx!.sendMessage(prompt); });
  act(() => {
    emit('stream_event', streamEvent({
      type: 'message_start',
      message: { id: 'assistant-1', role: 'assistant', model: 'test-model' },
    } as StreamEventMessage['event']));
  });
}

async function settleRun() {
  act(() => { emit('stream_event', streamEvent({ type: 'message_stop' } as StreamEventMessage['event'])); });
  act(() => { emit('result', { content: 'Done.' }); });
}

const steersSent = () => sendSteer.mock.calls.map((c) => c[0] as string);
const promptsSent = () => sendPrompt.mock.calls.map((c) => c[0] as string);

beforeEach(() => {
  handlers.clear();
  ctx = null;
  sendPrompt.mockClear();
  sendSteer.mockClear();
  abort.mockClear();
  (base.setModel as ReturnType<typeof vi.fn>).mockClear();
  (base.setRuntimeSelection as ReturnType<typeof vi.fn>).mockClear();
  (base.getRuntimeSelection as ReturnType<typeof vi.fn>).mockClear();
  (base.cancelQueuedSteers as ReturnType<typeof vi.fn>).mockReset().mockReturnValue([]);
  localStorage.clear();
  // Earlier chat-switch tests persist an active conversation for reloads.
  // Each case starts fresh, without triggering an unrelated transcript load.
  sessionStorage.clear();
  vi.stubGlobal('fetch', vi.fn(okJson));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'test-token',
    restUrl: 'http://localhost/wp-json/',
    pluginUrl: 'http://localhost/plugin/',
  };
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a message typed while the agent is working', () => {
  it('goes to the running turn immediately, not on the next one', async () => {
    renderChat();
    await startRun('I am creating a mobile sales website. Build the homepage and product pages.');

    act(() => ctx!.steerRun('Change the theme color to red.'));

    // Delivered NOW, while the run is still in flight.
    expect(steersSent()).toEqual(['Change the theme color to red.']);
    // And not as a second turn.
    expect(promptsSent()).toEqual([
      'I am creating a mobile sales website. Build the homepage and product pages.',
    ]);
  });

  it('does not stop or restart the run to deliver it', async () => {
    renderChat();
    await startRun('build the site');
    act(() => ctx!.steerRun('Change the theme color to red.'));

    /* The earlier design interrupted the run to get a message in. Steering
       rides the live turn, so nothing may be aborted — an abort here would
       throw away the work the instruction is meant to adjust. */
    expect(abort).not.toHaveBeenCalled();
  });

  it("delivers Atif's three follow-ups in the order they were typed, all mid-run", async () => {
    renderChat();
    await startRun('I am creating a mobile sales website. Build the homepage and product pages.');

    act(() => {
      ctx!.steerRun('Change the theme color to red.');
      ctx!.steerRun('Add a product comparison section.');
      ctx!.steerRun('Add a WhatsApp order button.');
    });

    expect(steersSent()).toEqual([
      'Change the theme color to red.',
      'Add a product comparison section.',
      'Add a WhatsApp order button.',
    ]);
    // All three landed without the run ever ending.
    expect(promptsSent()).toHaveLength(1);
    expect(abort).not.toHaveBeenCalled();
  });

  it('shows up in the thread straight away, in the order given', async () => {
    renderChat();
    await startRun('build the site');
    act(() => {
      ctx!.steerRun('Change the theme color to red.');
      ctx!.steerRun('Add a WhatsApp order button.');
    });

    await waitFor(() => {
      const userText = ctx!.messages.filter((m) => m.role === 'user').map((m) => m.content);
      expect(userText).toEqual([
        'build the site',
        'Change the theme color to red.',
        'Add a WhatsApp order button.',
      ]);
    });
  });

  it('ignores an empty or whitespace-only steer', async () => {
    renderChat();
    await startRun('build the site');

    act(() => { ctx!.steerRun('   '); });
    expect(sendSteer).not.toHaveBeenCalled();
  });
});

describe('when nothing is running', () => {
  it('a normal send still takes the ordinary prompt path', async () => {
    renderChat();
    await startRun('first');
    await settleRun();

    await act(async () => { await ctx!.sendMessage('second'); });

    expect(promptsSent()).toEqual(['first', 'second']);
    expect(sendSteer).not.toHaveBeenCalled();
  });
});

/**
 * The queued → delivered state on a steered message.
 *
 * A steer starts no new run indicator and the agent often says nothing about
 * it for a minute, so the bubble is otherwise indistinguishable from a message
 * that went nowhere. `steer_ack` — the backend's confirmation that it wrote the
 * instruction to the live agent's stdin — is the only positive signal there is,
 * and this is what turns it into something the user can see.
 */
const steeredStates = () =>
  (ctx!.messages ?? [])
    .filter((m) => m.role === 'user')
    .map((m) => m.steerState);

describe('telling the user their mid-run message actually landed', () => {
  it('marks it queued the moment it enters the thread', async () => {
    renderChat();
    await startRun('Build a pricing page.');

    act(() => { ctx!.steerRun('Make the buttons red.'); });

    expect(
      steeredStates(),
      'the opening prompt started its own turn and is not a steer',
    ).toEqual([undefined, 'queued']);
  });

  it('clears the queued state once the backend confirms delivery', async () => {
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });

    act(() => { emit('steer_ack'); });

    expect(steeredStates()).toEqual([undefined, 'delivered']);
  });

  it('shows an unconfirmed receipt honestly without resending the instruction', async () => {
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });
    const id = ctx!.messages[ctx!.messages.length - 1].id;
    act(() => { emit('steer_ack', { clientMessageId: id, confirmed: false }); });
    expect(steeredStates()).toEqual([undefined, 'unconfirmed']);
    expect(promptsSent()).toEqual(['Build a pricing page.']);
    await settleRun();
    expect(steeredStates()).toEqual([undefined, 'unconfirmed']);
  });

  it('a steer the backend already had (replayed after a dead socket) settles as unconfirmed, not resent', async () => {
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });
    const id = ctx!.messages[ctx!.messages.length - 1].id;
    act(() => { emit('steer_duplicate', { clientMessageId: id, conversationId: null, active: true }); });
    expect(steeredStates()).toEqual([undefined, 'unconfirmed']);
    expect(sendSteer).toHaveBeenCalledTimes(1);
    expect(promptsSent()).toEqual(['Build a pricing page.']);
  });

  it('matches a late receipt to its message after the previous Codex turn finished', async () => {
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });
    const id = ctx!.messages[ctx!.messages.length - 1].id;
    act(() => { emit('result', { content: 'Done.', provider: 'codex' }); });
    expect(steeredStates()).toEqual([undefined, 'unconfirmed']);
    act(() => { emit('steer_ack', { clientMessageId: id, delivery: 'next_turn' }); });
    expect(steeredStates()).toEqual([undefined, 'next_turn']);
    expect(sendSteer.mock.calls[0][2]).toBe(id);
  });

  it('keeps a cancelled pending steer unsent after Stop instead of replaying it', async () => {
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });
    const id = ctx!.messages[ctx!.messages.length - 1].id;
    act(() => { emit('result', { content: 'Stopped.', provider: 'codex' }); });
    act(() => { emit('steer_not_delivered', { clientMessageId: id, reason: 'stopped' }); });
    expect(steeredStates()).toEqual([undefined, 'not_delivered']);
    expect(promptsSent()).toEqual(['Build a pricing page.']);
  });

  it('settles three steers in the order they were sent, one ack each', async () => {
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('first'); });
    act(() => { ctx!.steerRun('second'); });
    act(() => { ctx!.steerRun('third'); });

    expect(steeredStates()).toEqual([undefined, 'queued', 'queued', 'queued']);

    act(() => { emit('steer_ack'); });
    expect(
      steeredStates(),
      'stdin is FIFO, so the first ack belongs to the first message',
    ).toEqual([undefined, 'delivered', 'queued', 'queued']);

    act(() => { emit('steer_ack'); });
    act(() => { emit('steer_ack'); });
    expect(steeredStates()).toEqual([undefined, 'delivered', 'delivered', 'delivered']);
  });

  it('never leaves a pill up once the turn is over', async () => {
    /* No further ack can arrive after `result`. Leaving the pill would promise
       a delivery that is never coming. */
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });
    expect(steeredStates()).toEqual([undefined, 'queued']);

    await settleRun();

    expect(steeredStates()).toEqual([undefined, 'delivered']);
  });

  it('drops the pill when the backend turns out not to speak steer', async () => {
    /* An older deployment answers with an unknown-message-type error. The text
       is re-sent as an ordinary prompt, so it is no longer waiting on a
       mid-run delivery and must stop claiming to be. */
    renderChat();
    await startRun('Build a pricing page.');
    act(() => { ctx!.steerRun('Make the buttons red.'); });

    act(() => { emit('error', { message: 'Unknown message type: steer' }); });

    expect(steeredStates()).toEqual([undefined, 'next_turn']);
    expect(promptsSent(), 'and the instruction is rescued onto the next turn').toEqual([
      'Build a pricing page.',
      'Make the buttons red.',
    ]);
  });

  it('leaves an ordinary prompt unmarked', async () => {
    renderChat();
    await act(async () => { await ctx!.sendMessage('Build a pricing page.'); });

    expect(
      steeredStates(),
      'a prompt that starts its own turn has a run indicator and needs no pill',
    ).toEqual([undefined]);
  });
});

/**
 * Pins #1290 B: a pure-text turn interrupted by a steer must read as ONE
 * continuous reply, not two bubbles bracketing the steer message.
 *
 * `steerRun` renders the correction as its own bubble the instant it's sent,
 * ahead of whatever answers it — so by the time the backend's continuation
 * (a second message_start, once it's found a natural pause) arrives, the
 * assistant bubble it's continuing is no longer the LAST message in the
 * array, the steer is. Before this fix that made the plain "last message is
 * a recent assistant reply" continuation check (H4, above) miss every time,
 * so a mid-run correction on a tool-less answer always looked like the first
 * answer got abandoned and a second, disconnected one started.
 */
describe('a pure-text answer interrupted by a steer', () => {
  it('keeps writing the SAME bubble instead of starting a new one', async () => {
    renderChat();
    await startRun('who is p of pk');

    act(() => { ctx!.steerRun('what is wpos'); });

    // The second message_start the continuation produces (#1290 B) — a new
    // stream id, same as any fresh turn would get from the CLI.
    act(() => {
      emit('stream_event', streamEvent({
        type: 'message_start',
        message: { id: 'assistant-2', role: 'assistant', model: 'test-model' },
      } as StreamEventMessage['event']));
    });

    const assistantMsgs = ctx!.messages.filter((m) => m.role === 'assistant');
    expect(assistantMsgs, 'one continuous reply, not two bubbles').toHaveLength(1);
    // Reuses the ORIGINAL bubble's id — 'assistant-2' is discarded, not a
    // second message that happens to render adjacent to the first.
    expect(assistantMsgs[0].id).toBe('assistant-1');

    // Transcript reads top-to-bottom as prompt, steer, reply — the merged
    // bubble sits AFTER the steer it's now continuing past, not stranded
    // above it.
    const roles = ctx!.messages.map((m) => m.role);
    expect(roles).toEqual(['user', 'user', 'assistant']);
  });
});

describe('an attachment added while the agent is working', () => {
  const image = {
    id: 'media-42',
    name: 'hero.png',
    type: 'image/png',
    size: 1234,
    wpUrl: 'http://localhost/wp-content/uploads/hero.png',
    wpMediaId: 42,
  };

  it('rides the steer into the running turn instead of waiting for the next one', async () => {
    renderChat();
    await startRun('build the site');

    act(() => ctx!.attachExistingFile(image));
    await waitFor(() => expect(ctx!.attachedFiles).toHaveLength(1));
    act(() => ctx!.steerRun('Use this image as the hero background.'));

    expect(sendSteer).toHaveBeenCalledTimes(1);
    expect(sendSteer.mock.calls[0][0]).toBe('Use this image as the hero background.');
    expect(sendSteer.mock.calls[0][1]).toEqual([expect.objectContaining({ id: 'media-42' })]);
    // Still one turn — the image did not force a new run.
    expect(promptsSent()).toEqual(['build the site']);
  });

  it('shows on the steered message and empties the tray', async () => {
    renderChat();
    await startRun('build the site');

    act(() => ctx!.attachExistingFile(image));
    await waitFor(() => expect(ctx!.attachedFiles).toHaveLength(1));
    act(() => ctx!.steerRun('Use this image as the hero background.'));

    await waitFor(() => {
      const steered = ctx!.messages.find((m) => m.content === 'Use this image as the hero background.');
      expect(steered?.files).toEqual([expect.objectContaining({ id: 'media-42' })]);
      expect(ctx!.attachedFiles).toEqual([]);
    });
  });

  it('sends no files field for a text-only steer', async () => {
    renderChat();
    await startRun('build the site');
    act(() => ctx!.steerRun('Change the theme color to red.'));
    expect(sendSteer.mock.calls[0][1]).toBeUndefined();
  });
});


describe('Codex beta review regressions', () => {
  it('a Codex selection never replaces or sends the saved Claude choice', () => {
    localStorage.setItem('wpchat_model', 'opus');
    renderChat();
    act(() => emit('model_set', {model:'codex',provider:'codex',runtimeOverride:true}));
    act(() => ctx!.setModel('codex'));
    expect(localStorage.getItem('wpchat_model')).toBe('opus');
    expect(base.setModel).not.toHaveBeenCalled();
    act(() => emit('model_set', {model:'sonnet',stored:false}));
    expect(base.setModel).toHaveBeenCalledWith('opus');
  });

  it('an old corrupted Codex preference is not asserted as Sonnet', () => {
    localStorage.setItem('wpchat_model', 'codex');
    renderChat();
    act(() => emit('model_set', {model:'opus',stored:false}));
    expect(base.setModel).not.toHaveBeenCalled();
    expect(ctx!.model).toBe('opus');
  });

  it('preparation preserves the running turn and clears its status on admission', async () => {
    renderChat(); await startRun('initial');
    act(() => emit('error', {code:'WORKSPACE_BUSY',retryable:true,message:'Workspace is being prepared.'}));
    expect(ctx!.error).toBeNull();
    expect(ctx!.isProcessing).toBe(true);
    expect(ctx!.notifications.find(n => n.id==='workspace-admission')).toMatchObject({type:'info',message:'Preparing your workspace…'});
    act(() => emit('connected'));
    expect(ctx!.notifications.some(n => n.id==='workspace-admission')).toBe(false);
  });

  it('capacity on an older backend offers manual retry instead of preparing forever', () => {
    renderChat();
    act(() => emit('error', {code:'STORAGE_CAPACITY',retryable:true,message:'Workspace storage is at capacity.'}));
    expect(ctx!.error).toBeNull();
    expect(ctx!.notifications.find(n => n.id==='workspace-admission')).toMatchObject({type:'error',actionLabel:'Retry'});
  });

  for (const ending of ['stop','error','clear'] as const) {
    it(`${ending} clears queued delivery without pretending the provider refused it`, async () => {
      renderChat(); await startRun('initial');
      act(() => ctx!.steerRun('follow-up'));
      const id = sendSteer.mock.calls[0][2];
      act(() => ending==='stop' ? ctx!.abort() : ending==='clear' ? ctx!.clearContext() : emit('error',{message:'terminal failure'}));
      if (ending==='clear') expect(ctx!.messages).toHaveLength(0);
      else expect(ctx!.messages.find(m => m.id===id)?.steerState).toBe('unconfirmed');
      act(() => emit('result',{provider:'claude',content:'later unrelated result'}));
      if (ending!=='clear') {
        expect(ctx!.messages.find(m => m.id===id)?.steerState).toBe('unconfirmed');
        act(() => emit('steer_ack',{clientMessageId:id,confirmed:true}));
        expect(ctx!.messages.find(m => m.id===id)?.steerState).toBe('delivered');
      }
      const count = sendPrompt.mock.calls.length;
      act(() => emit('error',{message:'Unknown message type: steer'}));
      expect(sendPrompt).toHaveBeenCalledTimes(count);
    });
  }

  it('Stop marks locally buffered input not delivered and permits no replay', async () => {
    renderChat(); await startRun('initial');
    act(() => ctx!.steerRun('buffered'));
    const id = sendSteer.mock.calls[0][2];
    (base.cancelQueuedSteers as ReturnType<typeof vi.fn>).mockReturnValue([id]);
    act(() => ctx!.abort());
    expect(ctx!.messages.find(m => m.id===id)?.steerState).toBe('not_delivered');
  });

  it('late receipts update the background conversation without replacing the visible one', async () => {
    renderChat(); await startRun('initial');
    act(() => layout.openConversationTab('conversation-a','A'));
    act(() => emit('conversation_created',{conversationId:'conversation-a',title:'A'}));
    act(() => ctx!.steerRun('follow-up A'));
    const id = sendSteer.mock.calls[0][2];
    vi.spyOn(conversationsApi, 'get').mockResolvedValue({conversation:{id:'conversation-b'},messages:[
      {id:'b',role:'user',content:'B history',metadata:{}}
    ]} as any);
    act(() => layout.openConversationTab('conversation-b','B'));
    await act(async () => { await ctx!.selectConversation('conversation-b'); });
    act(() => emit('steer_ack',{clientMessageId:id,confirmed:true}));
    expect(ctx!.messages.map(m => m.content)).toEqual(['B history']);
    await act(async () => { await ctx!.selectConversation('conversation-a'); });
    expect(ctx!.messages.find(m => m.id===id)?.steerState).toBe('delivered');
    expect(ctx!.messages.some(m => m.content==='B history')).toBe(false);
  });
});


describe('per-chat provider switching', () => {
  const selection = (extra: Record<string, unknown> = {}) => ({
    conversationId: null, supported: true, choices: ['codex', 'sonnet', 'opus'],
    model: 'codex', currentModel: 'codex', pending: false, ...extra,
  });

  it('waits for the scoped acknowledgement and leaves the active turn running', async () => {
    localStorage.setItem('wpchat_model', 'opus');
    renderChat();
    act(() => emit('model_set', { model: 'codex', runtimeSelectionSupported: true }));
    expect(base.getRuntimeSelection).toHaveBeenCalledWith(null);
    act(() => ctx!.setModel('sonnet'));
    expect(base.setModel).not.toHaveBeenCalled();
    act(() => emit('runtime_selection', selection()));
    await startRun('build the homepage');
    act(() => ctx!.setModel('sonnet'));
    expect(base.setRuntimeSelection).toHaveBeenCalledWith('sonnet', null);
    expect(ctx!.model).toBe('codex');
    expect(base.setModel).not.toHaveBeenCalled();
    act(() => emit('runtime_selection', selection({ model: 'sonnet', pending: true })));
    expect(ctx!.model).toBe('sonnet');
    expect(ctx!.providerSwitchPending).toBe(true);
    expect(ctx!.isProcessing).toBe(true);
    expect(abort).not.toHaveBeenCalled();
    expect(sendPrompt).toHaveBeenCalledTimes(1);
    expect(localStorage.getItem('wpchat_model')).toBe('opus');
    act(() => emit('runtime_selection', selection({ model: 'sonnet', currentModel: 'sonnet' })));
    expect(ctx!.providerSwitchPending).toBe(false);
  });

  it('ignores stale frames and errors for another chat', () => {
    renderChat();
    act(() => emit('runtime_selection', selection()));
    act(() => emit('runtime_selection', selection({ conversationId: 'other', model: 'opus' })));
    act(() => emit('runtime_selection_error', { conversationId: 'other', message: 'Old error' }));
    expect(ctx!.model).toBe('codex');
    expect(ctx!.notifications.some(n => n.id === 'provider-switch-error')).toBe(false);
    act(() => emit('runtime_selection_error', { conversationId: null, message: 'Please retry' }));
    expect(ctx!.notifications.find(n => n.id === 'provider-switch-error')?.message).toBe('Please retry');
  });

  it('does not send an unavailable choice or overwrite selection from legacy model frames', () => {
    renderChat();
    act(() => emit('runtime_selection', selection({ choices: ['sonnet', 'opus'], model: 'sonnet', currentModel: 'sonnet' })));
    act(() => ctx!.setModel('codex'));
    expect(base.setRuntimeSelection).not.toHaveBeenCalled();
    act(() => emit('model_set', { model: 'opus', stored: true }));
    expect(ctx!.model).toBe('sonnet');
  });
});
