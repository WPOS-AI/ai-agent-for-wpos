import type { Message, TodoItem } from '../types';

/**
 * Structured task list via a fenced ```todos block (kanban #735 / Plan B).
 * The TodoWrite tool is unavailable in the backend's headless CLI mode, so the
 * agent instead emits the task list as JSON inside a ```todos block. The chat
 * UI parses it (here) to drive the Tasks panel, and strips the raw block from
 * the displayed text. Shape matches TodoWrite's input.todos.
 *
 * In production (where TodoWrite exists) the agent emits the same block, so the
 * panel renders identically — the real-TodoWrite code path stays as a harmless
 * fallback. No double-render: callers prefer one source per message (block over
 * tool) via getMessageTodos().
 */

// Global so we can pick the LAST block — the agent re-emits an updated ```todos
// block on each status change within a turn, so the latest one is current state.
const TODOS_BLOCK_RE = /```todos\b\s*\n([\s\S]*?)```/gi;
// Open (still-streaming) or closed block(s) — used only for stripping from display.
const TODOS_BLOCK_STRIP_RE = /```todos\b[\s\S]*?(?:```|$)/gi;

/** Parse the TodoItem[] out of the LAST COMPLETE ```todos block (null until valid). */
export function extractTodosBlock(content?: string): TodoItem[] | null {
  if (!content) return null;
  const matches = [...content.matchAll(TODOS_BLOCK_RE)];
  if (!matches.length) return null;
  let parsed: any;
  try { parsed = JSON.parse(matches[matches.length - 1][1].trim()); } catch { return null; }
  const todos = Array.isArray(parsed?.todos)
    ? parsed.todos
    : (Array.isArray(parsed) ? parsed : null);
  if (!Array.isArray(todos) || !todos.length) return null;
  const valid: TodoItem[] = todos
    .filter((t: any) => t && typeof t.content === 'string')
    .map((t: any) => ({
      content: t.content,
      status: t.status === 'in_progress' || t.status === 'completed' ? t.status : 'pending',
      activeForm: typeof t.activeForm === 'string' ? t.activeForm : undefined,
    }));
  return valid.length ? valid : null;
}

/** Remove the ```todos … ``` block (incl. a still-open one mid-stream) from text. */
export function stripTodosBlock(content?: string): string {
  if (!content) return content || '';
  return content.replace(TODOS_BLOCK_STRIP_RE, '').trim();
}

/**
 * The todo list a single message carries, from EITHER source: a ```todos block
 * in its content (preferred — the cross-environment path) or a TodoWrite tool.
 * Returns null when the message has no todo source.
 *
 * Note this covers only the two SNAPSHOT sources. The Task* tools are not
 * snapshots and cannot be read from one message in isolation — see
 * collectTodoSnapshots().
 */
export function getMessageTodos(msg: Message): TodoItem[] | null {
  const fromBlock = extractTodosBlock(msg.content);
  if (fromBlock) return fromBlock;
  if (Array.isArray(msg.tools)) {
    for (const tool of msg.tools) {
      if (tool.name === 'TodoWrite' && Array.isArray((tool.input as any)?.todos)) {
        return (tool.input as any).todos as TodoItem[];
      }
    }
  }
  return null;
}

/* ── Task* tool fallback ───────────────────────────────────────────────────
 *
 * Newer Claude Code CLI builds ship TaskCreate/TaskUpdate and inject recurring
 * reminders urging the agent to use them. An agent that follows those reminders
 * tracks its progress there instead of in a ```todos block, and the Tasks panel
 * renders nothing while the calls show up as anonymous tool chips.
 *
 * These are NOT snapshots, so they can't be read one message at a time the way
 * a block can. TaskCreate carries only { subject, description } — the task
 * number lives in its RESULT string ("Task #1 created successfully: …") — and
 * TaskUpdate refers back to it as { taskId, status }. The list therefore has to
 * be accumulated forward across the turn.
 */

/** Bookkeeping tools that describe the checklist rather than do work. */
const TASK_CREATE_TOOL = 'TaskCreate';
const TASK_UPDATE_TOOL = 'TaskUpdate';

/** Pulls "1" out of "Task #1 created successfully: …". */
const TASK_ID_FROM_RESULT_RE = /task\s*#(\d+)/i;

/**
 * True for the tools that maintain the task list itself. Callers rendering the
 * work a todo contains should skip these, exactly as they skip TodoWrite.
 */
export function isTaskListTool(name: string): boolean {
  return name === TASK_CREATE_TOOL || name === TASK_UPDATE_TOOL || name === 'TaskList';
}

interface TaskEntry {
  content: string;
  status: TodoItem['status'];
}

/** Accumulator keyed by task number; insertion order is display order. */
export type TaskToolState = Map<string, TaskEntry>;

export function createTaskToolState(): TaskToolState {
  return new Map();
}

/** First non-blank string among the candidates. */
function firstString(...vals: unknown[]): string {
  for (const v of vals) {
    if (typeof v === 'string' && v.trim()) return v.trim();
  }
  return '';
}

/**
 * Anything outside the TodoItem vocabulary (e.g. "cancelled") reads as pending.
 * NOTE "deleted" never reaches here — applyTaskTools() intercepts it, because
 * it means "remove this task", not "this task is pending".
 */
function toTodoStatus(raw: unknown): TodoItem['status'] {
  return raw === 'in_progress' || raw === 'completed' ? raw : 'pending';
}

/**
 * Fallback task number for a create whose result string isn't readable yet.
 *
 * Highest existing number + 1, NOT `size + 1`: a deletion shrinks the map, and
 * `size + 1` would then re-issue a number a live task still holds — the create
 * would silently retitle that task instead of adding a row.
 */
function nextFallbackId(state: TaskToolState): number {
  let max = 0;
  for (const key of state.keys()) {
    const n = Number(key);
    if (Number.isFinite(n) && n > max) max = n;
  }
  return max + 1;
}

/**
 * Fold one message's TaskCreate/TaskUpdate calls into `state`.
 *
 * @returns Whether this message touched the task list, i.e. whether it should
 *          produce a snapshot of its own.
 */
export function applyTaskTools(msg: Message, state: TaskToolState): boolean {
  if (!Array.isArray(msg.tools)) return false;
  let touched = false;

  for (const tool of msg.tools) {
    const input = (tool.input ?? {}) as Record<string, unknown>;

    if (tool.name === TASK_CREATE_TOOL) {
      const content = firstString(input.subject, input.title, input.content, input.description);
      if (!content) continue;
      // Prefer the number the tool itself reports so updates line up even when a
      // create failed or its result is missing mid-stream; position is the
      // fallback, matching how the CLI numbers them (1-based, in order).
      const reported = typeof tool.result === 'string'
        ? TASK_ID_FROM_RESULT_RE.exec(tool.result)
        : null;
      const id = reported ? reported[1] : String(nextFallbackId(state));
      // set() on an existing key keeps its original position, which is what a
      // re-created/retitled task should do.
      state.set(id, { content, status: state.get(id)?.status ?? 'pending' });
      touched = true;
      continue;
    }

    if (tool.name === TASK_UPDATE_TOOL) {
      const id = input.taskId != null ? String(input.taskId) : '';
      const entry = id ? state.get(id) : undefined;
      // An update for a task we never saw created is dropped rather than
      // invented — a phantom row with no title is worse than a missing one.
      if (!entry) continue;
      // "deleted" is how TaskUpdate REMOVES a task — it is not a status a task
      // can sit in. Letting it fall through to toTodoStatus() would map it to
      // 'pending' and resurrect the row, and because TasksSummary.active counts
      // every non-completed todo, that one phantom keeps the panel `live` for
      // the rest of the turn: the activity icon stays green and it can never
      // settle into the dim "N completed" state this panel exists to show.
      if (input.status === 'deleted') {
        state.delete(id);
        touched = true;
        continue;
      }
      if (input.status !== undefined) entry.status = toTodoStatus(input.status);
      const retitled = firstString(input.subject, input.title, input.content);
      if (retitled) entry.content = retitled;
      touched = true;
    }
  }

  return touched;
}

/** Render the accumulator as the TodoItem[] every consumer already understands. */
export function taskToolTodos(state: TaskToolState): TodoItem[] {
  return [...state.values()].map(({ content, status }) => ({ content, status }));
}

/**
 * Settle the checklist once the run is over.
 *
 * A turn regularly ends without a final TodoWrite / ```todos update, so rows are
 * left in whatever status the agent last wrote — and BOTH unfinished statuses
 * have to settle, or the panel keeps describing a run that is not happening:
 *
 *  • `in_progress` — the step it was on when it stopped. Left alone the spinner
 *    keeps turning and the "N running" counter never clears.
 *  • `pending` — a step it never flagged. Very common when the turn ends on a
 *    question to the user ("start your local WordPress and say it's up"): the
 *    agent stops, and that row holds `active ≥ 1`, so the panel never goes
 *    away — a dead "In Queue" row under a green activity header, parked above
 *    the composer until the next send.
 *
 * Settling only the first is what made this look random: a turn that stopped
 * mid-step cleared itself, a turn that stopped on an untouched step left a row
 * stuck on screen for good.
 *
 * This is display reconciliation, NOT a claim the work happened. The turn is
 * over, so nothing is going to advance these rows, and every todo source is
 * turn-scoped (see collectTodoSnapshots) — the next send rebuilds the list from
 * nothing. The cost, accepted deliberately: a step the agent genuinely never got
 * to reads "completed" for the gap between the turn ending and the next send,
 * rather than staying on screen as work outstanding.
 *
 * Returns the same array when the run is live or nothing needs settling, so
 * callers keep their memoised identity.
 */
export function settleTodosAtRunEnd(todos: TodoItem[], isRunActive: boolean): TodoItem[] {
  if (isRunActive) return todos;
  if (!todos.some((t) => t.status !== 'completed')) return todos;
  return todos.map((t) => (t.status === 'completed' ? t : { ...t, status: 'completed' as const }));
}

/** One todo list as of a given message. */
export interface TodoSnapshot {
  msgIdx: number;
  ts: number;
  todos: TodoItem[];
}

/**
 * Every todo snapshot in the current turn, oldest first — the single source
 * both useTodos and useTodosWithSubSteps read.
 *
 * `sorted` must be chronological, and `lastUserIdx` bounds the turn: without it
 * a killed turn's stale list stays "current" forever and resurfaces on the next
 * send (see #stale-tasks-on-resend).
 *
 * `includeRestored` extends that boundary across a page reload. A conversation
 * rehydrated from the DB carries the last turn's ```todos block, so a refresh
 * mid-run used to repaint the panel as "4 active" forever — a checklist for a
 * run that died with the page. Callers pass their run-active signal here: while
 * a run is genuinely live (a resumed turn still streaming) restored messages
 * still count, and once idle they contribute nothing.
 *
 * A ```todos block (or TodoWrite) is already a complete snapshot, so it wins for
 * the message that carries it and the Task* accumulator is left untouched —
 * an agent using both cannot double-count.
 *
 * KNOWN LIMITATION, and deliberate: because the accumulator starts empty at
 * `lastUserIdx` and applyTaskTools() drops updates for tasks it never saw
 * created, a turn that only advances tasks CARRIED OVER from an earlier turn
 * (TaskUpdate calls with no TaskCreate of their own) produces no snapshots at
 * all, so no panel appears and those completions are invisible. Reconstructing
 * them would mean reading the task list from before the turn boundary, which is
 * exactly what the boundary exists to prevent (#stale-tasks-on-resend). The
 * panel is turn-scoped by design; this is the cost of that.
 */
export function collectTodoSnapshots(
  sorted: Message[],
  lastUserIdx: number,
  includeRestored = true,
): TodoSnapshot[] {
  const snapshots: TodoSnapshot[] = [];
  const taskState = createTaskToolState();
  // Whether a non-empty Task* snapshot has been emitted this turn — see the
  // empty-snapshot case below.
  let emittedTaskSnapshot = false;

  sorted.forEach((msg, idx) => {
    if (idx <= lastUserIdx) return;
    if (msg.role !== 'assistant') return;
    // Reloaded history describes a finished run — see `includeRestored`.
    if (!includeRestored && msg.restored) return;

    const explicit = getMessageTodos(msg);
    if (Array.isArray(explicit) && explicit.length) {
      snapshots.push({ msgIdx: idx, ts: msg.timestamp, todos: explicit });
      return;
    }

    if (applyTaskTools(msg, taskState)) {
      const todos = taskToolTodos(taskState);
      // An EMPTY list is only meaningful once something has been shown: it means
      // the agent deleted the last remaining task, and the panel must clear
      // rather than keep the last non-empty snapshot as "current". Before the
      // first snapshot, empty just means there is nothing to show yet.
      if (todos.length || emittedTaskSnapshot) {
        snapshots.push({ msgIdx: idx, ts: msg.timestamp, todos });
        if (todos.length) emittedTaskSnapshot = true;
      }
    }
  });

  return keepCompletedCompleted(snapshots);
}

/**
 * Progress through a turn's list only moves forward: a task that an earlier
 * snapshot reported completed stays completed in every later snapshot that still
 * lists it.
 *
 * Every snapshot is a whole list, and the newest wins, so anything that re-sends
 * the plan with its statuses reset (the agent re-creating the list from scratch,
 * a re-emitted ```todos block written before the last updates were folded in)
 * used to put the panel back to "everything queued" mid-run. Tasks are matched by
 * their text. Added and removed tasks follow the newest list as before, so a
 * deliberate change of plan still updates the total once.
 */
function keepCompletedCompleted(snapshots: TodoSnapshot[]): TodoSnapshot[] {
  const done = new Set<string>();
  return snapshots.map((snap) => {
    let changed = false;
    const todos = snap.todos.map((t) => {
      if (t.status === 'completed') { done.add(t.content); return t; }
      if (done.has(t.content)) { changed = true; return { ...t, status: 'completed' as const }; }
      return t;
    });
    return changed ? { ...snap, todos } : snap;
  });
}
