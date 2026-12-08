/**
 * WI-30 — pins the chat state ChatContext derives from the ```todos fence.
 *
 * `ChatProvider` is not a `useReducer` store: its message-list state machine is
 * `useMessages` (the "message-list reducer" the provider comments refer to), and
 * the Tasks-panel state it exposes is `useTodos(msgs.messages, isRunActive)`,
 * where `isRunActive` is the run signal scoped to the conversation on screen
 * (`isRunActiveForView`) — see ChatContext.tsx, "---- State ----" / "---- Todos
 * ----". This suite drives those REAL hooks with `renderHook`, wired together
 * exactly as the provider wires them, plus the provider's own consumer guard.
 *
 * Fixtures are copied VERBATIM out of the active v12 system prompt (cited
 * below), so the state transitions are pinned against the payload the backend
 * actually tells the agent to emit.
 *
 * What is pinned here:
 *   • a ```todos fence arriving as stream deltas only becomes a task list once
 *     its closing fence lands;
 *   • only the current turn (everything after the last user message) can drive
 *     the Tasks panel;
 *   • when the run goes idle a todo the agent left `in_progress` is reconciled
 *     to `completed`, and every derived counter follows;
 *   • `useTodosWithSubSteps` overrides the agent's `activeForm` with its own
 *     Figma-shaped subtitle and attributes tool calls to the todo that was
 *     running at the time;
 *   • messages rehydrated from the DB (`restored: true`) only drive the panel
 *     while a run is genuinely live — a refresh doesn't resurrect the last
 *     turn's checklist, and neither does a run in ANOTHER conversation;
 *   • `useChat()` outside a provider throws instead of returning a null context.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook, waitFor } from '@testing-library/react';
import { useChat } from '@/context/ChatContext';
import { useMessages } from '@/hooks/useMessages';
import { useTodos } from '@/hooks/useTodos';
import { useTodosWithSubSteps } from '@/hooks/useTodosWithSubSteps';
import { isRunActiveForView } from '@/utils/runScope';
import type { Message, StreamEventMessage, ToolUse } from '@/types';

/* ─────────────────────────── v12 prompt fixtures ───────────────────────────
 * Source of truth: backend/src/agents/prompts/general/v12.md — the
 * version selected by backend/src/agents/prompts/manifest.json:5.
 * ------------------------------------------------------------------------- */

/** VERBATIM — backend/src/agents/prompts/general/v12.md:549. */
const V12_TODOS_INITIAL =
  '{"todos":[{"content":"Create pricing widget","status":"in_progress"},{"content":"Add tier content and styling","status":"pending"},{"content":"Add to page","status":"pending"}]}';

/** VERBATIM — backend/src/agents/prompts/general/v12.md:553. */
const V12_TODOS_UPDATED =
  '{"todos":[{"content":"Create pricing widget","status":"completed"},{"content":"Add tier content and styling","status":"in_progress"},{"content":"Add to page","status":"pending"}]}';

/** VERBATIM — backend/src/agents/prompts/general/v12.md:547. */
const V12_INTRO = "I'll build a pricing page with 3 tiers and a monthly/yearly toggle.";

const todosFence = (payload: string): string => '```todos\n' + payload + '\n```';

const userMessage = (timestamp: number, content = 'Build me a pricing page'): Message => ({
  id: `user-${timestamp}`,
  role: 'user',
  content,
  timestamp,
});

const assistantMessage = (timestamp: number, content: string, tools?: ToolUse[]): Message => ({
  id: `assistant-${timestamp}`,
  role: 'assistant',
  content,
  timestamp,
  tools,
});

const toolUse = (over: Partial<ToolUse> & Pick<ToolUse, 'name'>): ToolUse => ({
  id: `tool-${over.name}`,
  displayName: over.name,
  input: {},
  status: 'success',
  ...over,
});

describe('the chat context consumer guard', () => {
  it('refuses to hand out chat state outside a ChatProvider', () => {
    // React re-throws render errors through a synthetic DOM event so devtools
    // get a useful stack; swallow both that and React's own console noise so a
    // deliberately failing render doesn't look like a broken suite.
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    const swallow = (event: ErrorEvent) => event.preventDefault();
    window.addEventListener('error', swallow);
    try {
      expect(
        () => renderHook(() => useChat()),
        'a component that forgot the provider fails loudly instead of reading a null context',
      ).toThrow('useChat must be used within ChatProvider');
    } finally {
      window.removeEventListener('error', swallow);
      consoleError.mockRestore();
    }
  });
});

describe('a ```todos fence arriving over the stream', () => {
  const streamEvent = (event: StreamEventMessage['event']): StreamEventMessage =>
    ({ type: 'stream_event', event }) as StreamEventMessage;

  const textDelta = (text: string) =>
    streamEvent({ type: 'content_block_delta', delta: { type: 'text_delta', text } });

  /* Wires the two hooks the way ChatProvider does: the live run signal fed to
     useTodos is the message-list machine's own streaming flag. */
  function useStreamedTasksPanel() {
    const msgs = useMessages();
    const todos = useTodos(msgs.messages, msgs.isStreaming);
    return { msgs, todos };
  }

  it('shows no tasks while the block is still missing its closing fence', async () => {
    const { result } = renderHook(() => useStreamedTasksPanel());

    act(() => {
      result.current.msgs.handleStreamEvent(
        streamEvent({
          type: 'message_start',
          message: { id: 'assistant-stream-1', role: 'assistant', model: 'test-model' },
        }),
      );
    });
    act(() => {
      result.current.msgs.handleStreamEvent(textDelta(V12_INTRO + '\n\n```todos\n' + V12_TODOS_INITIAL));
    });

    await waitFor(() =>
      expect(
        result.current.msgs.messages[0].content,
        'the partially streamed block has reached the message content',
      ).toContain('```todos'),
    );

    expect(
      result.current.todos.totalCount,
      'a half-streamed block must not flash a partial task list into the panel',
    ).toBe(0);
  });

  it('opens the task list the moment the closing fence lands', async () => {
    const { result } = renderHook(() => useStreamedTasksPanel());

    act(() => {
      result.current.msgs.handleStreamEvent(
        streamEvent({
          type: 'message_start',
          message: { id: 'assistant-stream-2', role: 'assistant', model: 'test-model' },
        }),
      );
    });
    act(() => {
      result.current.msgs.handleStreamEvent(textDelta(V12_INTRO + '\n\n```todos\n' + V12_TODOS_INITIAL));
    });
    act(() => {
      result.current.msgs.handleStreamEvent(textDelta('\n```'));
    });
    act(() => {
      result.current.msgs.handleStreamEvent(streamEvent({ type: 'content_block_stop' }));
    });

    expect(
      result.current.todos.currentTodos.map((t) => t.content),
      'the completed block yields the three tasks the v12 example emits',
    ).toEqual(['Create pricing widget', 'Add tier content and styling', 'Add to page']);
    expect(
      result.current.todos.hasActiveTodos,
      'the first task is in_progress, so the panel reports active work',
    ).toBe(true);
  });

  it('settles the lingering task when the run ends without a final block', async () => {
    const { result } = renderHook(() => useStreamedTasksPanel());

    act(() => {
      result.current.msgs.handleStreamEvent(
        streamEvent({
          type: 'message_start',
          message: { id: 'assistant-stream-3', role: 'assistant', model: 'test-model' },
        }),
      );
    });
    act(() => {
      result.current.msgs.handleStreamEvent(textDelta('```todos\n' + V12_TODOS_INITIAL + '\n```'));
    });
    act(() => {
      result.current.msgs.handleStreamEvent(streamEvent({ type: 'content_block_stop' }));
    });
    act(() => {
      result.current.msgs.handleStreamEvent(streamEvent({ type: 'message_stop' }));
    });

    expect(
      result.current.todos.currentTodos.map((t) => t.status),
      'once the run is idle every task the agent left open is treated as completed',
    ).toEqual(['completed', 'completed', 'completed']);
    expect(
      result.current.todos.hasActiveTodos,
      'so nothing is left reporting active work',
    ).toBe(false);
  });
});

describe('which turn drives the Tasks panel', () => {
  it('reads the newest block the assistant re-emitted in this turn', () => {
    const messages = [
      userMessage(1000),
      assistantMessage(2000, V12_INTRO + '\n' + todosFence(V12_TODOS_INITIAL)),
      assistantMessage(3000, todosFence(V12_TODOS_UPDATED)),
    ];

    const { result } = renderHook(() => useTodos(messages));

    expect(
      result.current.currentTodos.map((t) => t.status),
      'the latest re-emitted block is the current state of the panel',
    ).toEqual(['completed', 'in_progress', 'pending']);
    expect(result.current.completedCount, 'one of the three tasks is done').toBe(1);
    expect(result.current.totalCount, 'all three tasks stay in the panel').toBe(3);
  });

  it('drops a killed turn’s task list once the user sends a new message', () => {
    const messages = [
      userMessage(1000),
      assistantMessage(2000, todosFence(V12_TODOS_INITIAL)),
      userMessage(3000, 'actually, do something else'),
    ];

    const { result } = renderHook(() => useTodos(messages));

    expect(
      result.current.totalCount,
      'a stale block from before the newest user message must not resurface',
    ).toBe(0);
  });

  it('ignores a task list quoted back by the user', () => {
    const messages = [
      assistantMessage(1000, 'Here is the plan.'),
      userMessage(2000, 'you emitted ' + todosFence(V12_TODOS_INITIAL)),
    ];

    const { result } = renderHook(() => useTodos(messages));

    expect(
      result.current.totalCount,
      'only assistant messages can drive the Tasks panel',
    ).toBe(0);
  });

  it('reports an empty panel for a turn that never emitted a block', () => {
    const messages = [userMessage(1000), assistantMessage(2000, 'Changed the heading to blue.')];

    const { result } = renderHook(() => useTodos(messages));

    expect(result.current.totalCount, 'a single-step turn has no task list').toBe(0);
    expect(result.current.hasActiveTodos, 'and reports no active work').toBe(false);
  });
});

describe('settling the checklist the agent left unfinished', () => {
  const messages = [userMessage(1000), assistantMessage(2000, todosFence(V12_TODOS_UPDATED))];

  it('leaves the running task alone while the run is still live', () => {
    const { result } = renderHook(() => useTodos(messages, true));

    expect(
      result.current.currentTodos.map((t) => t.status),
      'a live run keeps the statuses the agent reported',
    ).toEqual(['completed', 'in_progress', 'pending']);
    expect(result.current.hasActiveTodos, 'and the panel still reports active work').toBe(true);
  });

  it('settles every unfinished task the moment the run goes idle', () => {
    const { result, rerender } = renderHook(({ live }: { live: boolean }) => useTodos(messages, live), {
      initialProps: { live: true },
    });

    expect(result.current.completedCount, 'one task is done while the run is live').toBe(1);

    rerender({ live: false });

    expect(
      result.current.currentTodos.map((t) => t.status),
      'the turn is over, so nothing is going to advance the rows it left behind',
    ).toEqual(['completed', 'completed', 'completed']);
    expect(result.current.completedCount, 'the completed counter follows').toBe(3);
    expect(result.current.hasActiveTodos, 'and the panel stops reporting active work').toBe(false);
  });

  /* The screenshot bug: the agent ended its turn asking the user to start their
     local WordPress, leaving the sync step untouched. Settling only the running
     task left that row on screen as "In Queue" under a green activity header,
     with nothing that could ever pick it up. */
  it('settles a task the agent never even started', () => {
    const stoppedShort =
      '{"todos":[{"content":"Make all buttons red","status":"completed"},{"content":"Sync to WordPress + publish pages","status":"pending"}]}';
    const messagesStoppedShort = [userMessage(1000), assistantMessage(2000, todosFence(stoppedShort))];

    const { result } = renderHook(() => useTodos(messagesStoppedShort, false));

    expect(
      result.current.currentTodos.map((t) => t.status),
      'a run that ends on an untouched step must not leave a dead "In Queue" row behind',
    ).toEqual(['completed', 'completed']);
  });
});

describe('a conversation reloaded after a page refresh', () => {
  /* The turn the browser was closed on: the agent wrote the checklist, then the
     page went away before it could finish. The DB still holds the block, and
     useConversations stamps every rehydrated message `restored: true`. */
  const restored = (msg: Message): Message => ({ ...msg, restored: true });
  const reloadedTurn = [
    restored(userMessage(1000)),
    restored(assistantMessage(2000, todosFence(V12_TODOS_INITIAL))),
  ];

  it('shows no tasks for a run that died with the page', () => {
    const { result } = renderHook(() => useTodos(reloadedTurn, false));

    expect(
      result.current.totalCount,
      'a checklist from a run that ended when the page closed must not repaint as active',
    ).toBe(0);
    expect(result.current.hasActiveTodos, 'and nothing reports as running').toBe(false);
  });

  it('still shows them while a resumed run is genuinely streaming', () => {
    const { result } = renderHook(() => useTodos(reloadedTurn, true));

    expect(
      result.current.totalCount,
      'a turn the backend is still running keeps its checklist on screen',
    ).toBe(3);
  });

  it('drops the sub-step panel for the dead turn too', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(reloadedTurn, false));

    expect(result.current.currentTodos, 'the right-panel task card clears as well').toEqual([]);
  });

  it('leaves live messages of a fresh turn untouched', () => {
    const resend = [
      ...reloadedTurn,
      userMessage(3000, 'continue'),
      assistantMessage(4000, todosFence(V12_TODOS_UPDATED)),
    ];

    const { result } = renderHook(() => useTodos(resend, false));

    expect(
      result.current.totalCount,
      'the checklist the agent writes after the reload renders normally',
    ).toBe(3);
  });
});

describe('a conversation opened while a DIFFERENT one is still running', () => {
  /* The supported concurrent state (sendMessage's "Another conversation is
     still processing" guard exists because of it): conversation A is mid-run
     and the user switches to conversation B. Nothing on the switch path stops
     A's run, so `isProcessing`/`isStreaming` both stay true — and B's messages
     all come back from the DB as `restored: true`. The provider therefore
     scopes the run signal to the conversation on screen BEFORE the todo hooks
     see it (isRunActiveForView), which is what this pins. */
  const restored = (msg: Message): Message => ({ ...msg, restored: true });
  const conversationFromDb = [
    restored(userMessage(1000)),
    restored(assistantMessage(2000, todosFence(V12_TODOS_INITIAL))),
  ];

  /** The provider's own wiring — ChatContext.tsx, "---- State ----". */
  const runActiveHere = (viewedConversationId: string | null) => isRunActiveForView({
    isProcessing: true,
    isStreaming: true,
    processingConversationId: 'convo-A',
    viewedConversationId,
  });

  it('leaves the viewed conversation\'s checklist off screen', () => {
    const { result } = renderHook(() => useTodos(conversationFromDb, runActiveHere('convo-B')));

    expect(
      result.current.totalCount,
      'B\'s last turn is over; a run in A must not repaint its checklist as active',
    ).toBe(0);
    expect(result.current.hasActiveTodos, 'and nothing in B reports as running').toBe(false);
  });

  it('keeps the sub-step panel empty for it too', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(conversationFromDb, runActiveHere('convo-B')));

    expect(result.current.currentTodos, 'the right-panel task card clears as well').toEqual([]);
  });

  it('shows the checklist again on the conversation that is actually running', () => {
    const { result } = renderHook(() => useTodos(conversationFromDb, runActiveHere('convo-A')));

    expect(
      result.current.totalCount,
      'switching back to the running conversation restores its live plan',
    ).toBe(3);
  });
});

describe('the task subtitles and sub-steps the Tasks panel renders', () => {
  const NOW = new Date('2026-07-27T12:00:00Z').getTime();

  /* One turn: the agent opens the list, reads a file, then re-emits the list
     with the first task done and the second running while a Bash call is live. */
  const turn: Message[] = [
    userMessage(NOW - 120_000),
    assistantMessage(NOW - 60_000, todosFence(V12_TODOS_INITIAL), [
      toolUse({ name: 'Read', id: 'tool-read', input: { file_path: '/var/www/site/style.css' }, status: 'success' }),
      toolUse({ name: 'TodoWrite', id: 'tool-todowrite', status: 'success' }),
    ]),
    assistantMessage(NOW - 30_000, todosFence(V12_TODOS_UPDATED), [
      toolUse({
        name: 'Bash',
        id: 'tool-bash',
        input: { command: 'wp plugin activate wpcursor-ewb --path=/var/www/html --quiet' },
        status: 'running',
      }),
    ]),
  ];

  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(NOW);
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('reads the newest snapshot even when the messages arrive out of order', () => {
    const shuffled = [turn[2], turn[0], turn[1]];
    const { result } = renderHook(() => useTodosWithSubSteps(shuffled));

    expect(
      result.current.currentTodos.map((t) => t.status),
      'messages are ordered by timestamp before the newest snapshot is chosen',
    ).toEqual(['completed', 'in_progress', 'pending']);
  });

  it('describes a finished task by how long it took', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    expect(
      result.current.currentTodos[0].activeForm,
      'a completed task reports its duration between the two snapshots',
    ).toBe('Finished in 30 seconds');
  });

  it('describes a running task by its step progress and how long ago it started', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    expect(
      result.current.currentTodos[1].activeForm,
      'a running task reports completed-of-total steps plus its start time',
    ).toBe('0 of 1 steps · started 30s ago');
  });

  it('leaves a queued task with no subtitle so the renderer can say "In queue"', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    expect(
      result.current.currentTodos[2].activeForm,
      'a pending task carries no computed subtitle',
    ).toBeUndefined();
  });

  it('settles the whole checklist once the run ends, queued rows included', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn, false));

    expect(
      result.current.currentTodos.map((t) => t.status),
      'nothing is left for the panel to count as active after the turn is over',
    ).toEqual(['completed', 'completed', 'completed']);
  });

  it('times a settled task from when it started, and says only "Finished" for one that never did', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn, false));

    expect(
      result.current.currentTodos[1].activeForm,
      'the step the agent stopped mid-way through ran until the turn ended',
    ).toBe('Finished in 30 seconds');
    expect(
      result.current.currentTodos[2].activeForm,
      'a step that never started has no duration to report — inventing one would be a lie',
    ).toBe('Finished');
  });

  it('overrides an activeForm the agent supplied itself', () => {
    const withActiveForm = [
      userMessage(NOW - 60_000),
      assistantMessage(
        NOW - 30_000,
        todosFence('{"todos":[{"content":"Add to page","status":"pending","activeForm":"Adding to page"}]}'),
      ),
    ];
    const { result } = renderHook(() => useTodosWithSubSteps(withActiveForm));

    expect(
      result.current.currentTodos[0].activeForm,
      'the Figma-shaped subtitle always wins over the agent-supplied one',
    ).toBeUndefined();
  });

  it('attributes the tool calls that ran to the task that was running at the time', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    expect(
      result.current.subStepsByTodo['Create pricing widget'].map((s) => s.toolName),
      'every tool call inside the task’s in_progress window becomes a sub-step',
    ).toEqual(['Read', 'Bash']);
    expect(
      result.current.subStepsByTodo['Add tier content and styling'].map((s) => s.toolName),
      'the task that started later only owns the calls made after it started',
    ).toEqual(['Bash']);
  });

  it('never lists the TodoWrite bookkeeping call as a sub-step', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    const everySubStep = Object.values(result.current.subStepsByTodo).flat();
    expect(
      everySubStep.some((s) => s.toolName === 'TodoWrite'),
      'the task-list tool is bookkeeping, not work the user should see',
    ).toBe(false);
  });

  it('labels each sub-step with a readable description of what the tool did', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    const [read, bash] = result.current.subStepsByTodo['Create pricing widget'];
    expect(read.content, 'a file read is described by the file’s basename').toBe('Read style.css');
    expect(
      bash.content,
      'a long shell command is truncated so it fits the Tasks panel row',
    ).toBe('Bash wp plugin activate wpcursor-ewb --path=/…');
  });

  it('marks a finished sub-step with how long it ran and a live one as still running', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn));

    const [read, bash] = result.current.subStepsByTodo['Create pricing widget'];
    expect(read.status, 'a tool that returned successfully is a completed step').toBe('completed');
    expect(read.durationLabel, 'its duration is the gap to the next message').toBe('30s');
    expect(bash.status, 'a tool still executing is a running step').toBe('running');
  });

  it('settles a task the agent left running once the run goes idle', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turn, false));

    expect(
      result.current.currentTodos[1].status,
      'an idle run closes out the task the agent never marked done',
    ).toBe('completed');
    expect(
      result.current.currentTodos[1].activeForm,
      'and the reconciled task falls back to "now" for its finish time',
    ).toBe('Finished in 30 seconds');
    expect(result.current.hasActiveTodos, 'nothing is left reporting active work').toBe(false);
  });

  it('reports an empty panel when the turn carries no task list at all', () => {
    const { result } = renderHook(() =>
      useTodosWithSubSteps([userMessage(NOW - 1000), assistantMessage(NOW, 'Changed the heading to blue.')]),
    );

    expect(result.current.totalCount, 'no block means no tasks').toBe(0);
    expect(result.current.subStepsByTodo, 'and no sub-steps').toEqual({});
  });
});

/**
 * A mid-run steer must not clear the running turn's checklist.
 *
 * The Tasks panel is scoped to assistant messages after the message that
 * STARTED the turn. When that was "after the last user message", typing a
 * correction mid-run moved the boundary past every snapshot the run had
 * produced — the panel emptied on the spot and the first task looked stopped
 * and replaced. See utils/turnBoundary.
 */
describe('typing a correction while the agent is working', () => {
  const steered = (timestamp: number, content = 'Also make the buttons red'): Message => ({
    id: `steer-${timestamp}`,
    role: 'user',
    content,
    timestamp,
    steerState: 'queued',
  });

  const turnWithSteer = [
    userMessage(1000),
    assistantMessage(2000, todosFence(V12_TODOS_UPDATED)),
    steered(3000),
  ];

  it('leaves the running checklist exactly where it was', () => {
    const { result } = renderHook(() => useTodos(turnWithSteer, true));

    expect(
      result.current.currentTodos.map((t) => t.status),
      'the plan belongs to the turn that is still running, not to the correction',
    ).toEqual(['completed', 'in_progress', 'pending']);
  });

  it('survives several corrections in a row', () => {
    const many = [...turnWithSteer, steered(4000, 'and a bigger heading'), steered(5000, 'and centre it')];
    const { result } = renderHook(() => useTodos(many, true));

    expect(result.current.totalCount, 'three steers are still one turn').toBe(3);
  });

  it('keeps the sub-steps attributed to the running task', () => {
    const { result } = renderHook(() => useTodosWithSubSteps(turnWithSteer, true));

    expect(
      result.current.currentTodos.map((t) => t.content),
      'the Tasks panel still has rows to show',
    ).toHaveLength(3);
  });

  it('still clears the checklist when the user genuinely starts a new turn', () => {
    /* The boundary has to keep working for real prompts, or a killed turn's
       stale plan comes back on the next send (#stale-tasks-on-resend). */
    const nextTurn = [...turnWithSteer, userMessage(6000, 'Now do something else')];
    const { result } = renderHook(() => useTodos(nextTurn, true));

    expect(result.current.totalCount, 'a fresh prompt starts from an empty plan').toBe(0);
  });
});
