import * as React from 'react';
import type { Message, TodoItem, ToolUse } from '../types';
import { collectTodoSnapshots, isTaskListTool, settleTodosAtRunEnd } from '../utils/todosBlock';
import { lastTurnStartIndex } from '../utils/turnBoundary';
import { t as translate } from '../i18n';

export interface TodoSubStep {
  toolName: string;
  content: string;
  status: 'completed' | 'running' | 'queued';
  durationLabel?: string;
}

export interface UseTodosWithSubStepsReturn {
  /** Todos enriched with a computed `activeForm` subtitle that matches Figma:
   *  • in_progress → "X of Y steps · started Nm ago"
   *  • completed   → "Finished in N minutes"  (Figma 4708:1363)
   *  • pending     → undefined (renderer falls back to "In queue") */
  currentTodos: TodoItem[];
  subStepsByTodo: Record<string, TodoSubStep[]>;
  completedCount: number;
  totalCount: number;
  hasActiveTodos: boolean;
}

/* ── Time formatters ── */

function formatAgo(deltaMs: number): string {
  const sec = Math.max(1, Math.floor(deltaMs / 1000));
  if (sec < 60) return translate('notify.time.secondsAgo', { n: sec });
  const min = Math.floor(sec / 60);
  if (min < 60) return translate('notify.time.minutesAgo', { n: min });
  const hr = Math.floor(min / 60);
  if (hr < 24) return translate('notify.time.hoursAgo', { n: hr });
  return translate('notify.time.daysAgo', { n: Math.floor(hr / 24) });
}

function formatDuration(deltaMs: number): string {
  const sec = Math.max(1, Math.floor(deltaMs / 1000));
  if (sec < 60) return translate('notify.time.seconds', { count: sec });
  const min = Math.floor(sec / 60);
  if (min < 60) return translate('notify.time.minutes', { count: min });
  const hr = Math.floor(min / 60);
  return translate('notify.time.hours', { count: hr });
}

/**
 * Tracks the current TodoWrite snapshot and, for each todo, the tool calls
 * that ran during its `in_progress` window — plus a Figma-shaped subtitle
 * (`activeForm`) describing progress + timing.
 *
 * `isRunActive` = the agent is genuinely still working (WS run in flight or a
 * message still streaming). When it's false the run has ended, so every todo the
 * agent left unfinished — the step it stopped mid-way through AND the steps it
 * never flagged at all — is settled to `completed` (see settleTodosAtRunEnd).
 * This keeps the cooking-preview loaders, the Tasks-panel counters and the
 * "Task completed" banner from lingering in "building" mode forever, and stops a
 * never-started row parking itself above the composer as a permanent "In Queue".
 * Defaults to `true` (no reconciliation) for callers that don't track run state.
 */
export function useTodosWithSubSteps(
  messages: Message[],
  isRunActive = true,
): UseTodosWithSubStepsReturn {
  return React.useMemo(() => {
    const sorted = [...messages].sort((a, b) => a.timestamp - b.timestamp);

    // Only consider assistant messages from the CURRENT turn (after the
    // message that STARTED it). Without this bound, a killed turn's stale
    // ```todos block stays "current" forever and resurfaces once runStopped
    // is re-armed by the next sendMessage — see #stale-tasks-on-resend.
    // A mid-run steer is not a boundary: it rides the running turn, and
    // counting it emptied the panel the moment the user typed (turnBoundary).
    const lastUserIdx = lastTurnStartIndex(sorted);

    // Three todo sources, newest wins: a ```todos block (headless path), a
    // TodoWrite tool, or accumulated TaskCreate/TaskUpdate calls. Messages
    // rehydrated from the DB only count while a run is genuinely live, so a
    // page refresh doesn't repaint the last turn's dead checklist. See
    // collectTodoSnapshots().
    const snapshots = collectTodoSnapshots(sorted, lastUserIdx, isRunActive);

    if (snapshots.length === 0) {
      return { currentTodos: [], subStepsByTodo: {}, completedCount: 0, totalCount: 0, hasActiveTodos: false };
    }

    const latestSnapshot = snapshots[snapshots.length - 1];
    /* Settle whatever the agent left unfinished once the run is idle. Applied to
       the snapshot rather than row-by-row below so this hook and useTodos share
       one rule; `snapshots` itself keeps its raw statuses, which is what the
       in_progress window scan below needs to find when each todo started. */
    const settledTodos = advanceStaleTodos(
      enforceSequentialTasks(settleTodosAtRunEnd(latestSnapshot.todos, isRunActive), isRunActive),
      sorted,
      // From the agent's latest list on: that list already says what it has done,
      // so only the work after it can put the display ahead of it.
      Math.max(lastUserIdx, latestSnapshot.msgIdx),
      isRunActive,
    );
    const subStepsByTodo: Record<string, TodoSubStep[]> = {};
    const enrichedTodos: TodoItem[] = [];
    const now = Date.now();
    /* A tool call is shown under ONE task: the first (in list order) whose window
       holds it. Otherwise a task that is marked in progress early and never closed
       (the last one, when the agent skips updates) swallows every tool of the run. */
    const claimed = new Set<string>();

    for (const todo of settledTodos) {
      // Find first snapshot where this todo was in_progress
      const startSnapIdx = snapshots.findIndex((s) =>
        s.todos.some((t) => t.content === todo.content && t.status === 'in_progress')
      );

      let subSteps: TodoSubStep[] = [];
      let startedAt: number | null = null;
      let completedAt: number | null = null;
      let endSnapIdx = -1;

      if (startSnapIdx !== -1) {
        startedAt = snapshots[startSnapIdx].ts;
        // Find first later snapshot where it left in_progress
        for (let i = startSnapIdx + 1; i < snapshots.length; i++) {
          const t = snapshots[i].todos.find((tt) => tt.content === todo.content);
          if (!t || t.status !== 'in_progress') {
            endSnapIdx = i;
            if (t && t.status === 'completed') completedAt = snapshots[i].ts;
            break;
          }
        }
        const startMsgIdx = snapshots[startSnapIdx].msgIdx;
        const endMsgIdx = endSnapIdx === -1 ? sorted.length - 1 : snapshots[endSnapIdx].msgIdx;

        for (let i = startMsgIdx; i <= endMsgIdx && i < sorted.length; i++) {
          const msg = sorted[i];
          if (!msg.tools) continue;
          for (let j = 0; j < msg.tools.length; j++) {
            const tool = msg.tools[j];
            // The checklist's own bookkeeping is not work done inside a todo.
            if (tool.name === 'TodoWrite' || isTaskListTool(tool.name)) continue;
            const key = `${i}:${j}`;
            // A window still open at the end (never closed by a later list) skips what earlier tasks already show; a closed one
            // may share its boundary message with its neighbour, as before.
            if (endSnapIdx === -1 && claimed.has(key)) continue;
            if (endSnapIdx === -1 || i < endMsgIdx) claimed.add(key); // the boundary message belongs to the next task too
            let status: TodoSubStep['status'] = 'queued';
            if (tool.status === 'success' || tool.status === 'error') status = 'completed';
            else if (tool.status === 'running' || tool.status === 'pending') status = 'running';

            let durationLabel: string | undefined;
            const nextMsg = sorted[i + 1];
            if (nextMsg && nextMsg.timestamp > msg.timestamp) {
              const seconds = Math.max(1, Math.round((nextMsg.timestamp - msg.timestamp) / 1000));
              if (status === 'completed') durationLabel = translate('notify.time.secondsShort', { n: seconds });
              else if (status === 'running') durationLabel = translate('notify.time.secondsApprox', { n: seconds });
            }
            if (status === 'queued') durationLabel = translate('notify.todo.queued');

            subSteps.push({ toolName: tool.name, content: formatToolDescription(tool), status, durationLabel });
          }
        }
      }
      // No in-progress window (the chat advanced this task itself, or it came from a
      // carried list): show the turn's tools that belong to it, so it still expands.
      if (subSteps.length === 0 && todo.status === 'in_progress') {
        subSteps = fallbackSubSteps(todo.content, sorted, lastUserIdx, claimed);
      }
      subStepsByTodo[todo.content] = subSteps;

      // Compute Figma-shaped subtitle (always overrides user-provided activeForm
      // so the visual matches the design):
      //   • in_progress → "X of Y steps · started Nm ago"  (Figma 4708:1415)
      //   • completed   → "Finished in N minutes"           (Figma 4708:1363)
      //   • pending     → undefined → renderer falls back to "In queue"
      let computedSubtitle: string | undefined;
      if (todo.status === 'in_progress') {
        const completed = subSteps.filter((s) => s.status === 'completed').length;
        const total = subSteps.length;
        const stepsPart = total > 0 ? `${translate('notify.todo.stepsOf', { completed, total })} · ` : '';
        const agoPart = startedAt ? translate('notify.todo.started', { ago: formatAgo(now - startedAt) }) : translate('notify.todo.starting');
        computedSubtitle = `${stepsPart}${agoPart}`;
      } else if (todo.status === 'completed') {
        /* A todo settled at run end has no `completedAt` snapshot. One that had
           started ran until the turn stopped, so "now" is its finish time; one
           the agent never started has no duration to report at all and just
           reads "Finished". */
        const endAt = completedAt ?? (!isRunActive && startedAt ? now : null);
        if (startedAt && endAt) {
          computedSubtitle = translate('notify.todo.finishedIn', { duration: formatDuration(endAt - startedAt) });
        } else {
          computedSubtitle = translate('notify.todo.finished');
        }
      }

      enrichedTodos.push({ ...todo, activeForm: computedSubtitle });
    }

    const completedCount = enrichedTodos.filter((t) => t.status === 'completed').length;
    const hasActiveTodos = enrichedTodos.some((t) => t.status === 'in_progress');

    return {
      currentTodos: enrichedTodos,
      subStepsByTodo,
      completedCount,
      totalCount: enrichedTodos.length,
      hasActiveTodos,
    };
  }, [messages, isRunActive]);
}

type Phase = 'inspect' | 'media' | 'widget' | 'page' | 'verify';
const PHASE_ORDER: Phase[] = ['inspect', 'media', 'widget', 'page', 'verify'];

/** Which phase of a build a tool call belongs to, from its name. Unrelated
 *  tools (null) never move the checklist. */
export function toolPhase(tool: Pick<ToolUse, 'name' | 'displayName'>): Phase | null {
  const n = `${tool.name} ${tool.displayName}`.toLowerCase().replace(/[_-]+/g, ' ');
  if (/preview|screenshot|snapshot|navigate|verify/.test(n)) return 'verify';
  if (/\blist|\bget\b|\bread|\bpull|site info|\binfo\b|brand|theme|\bcheck|diagnos|status/.test(n)) return 'inspect';
  if (/image|\bmedia\b|\bfal\b|photo/.test(n)) return 'media';
  if (/\bpage\b|elementor/.test(n)) return 'page';
  if (/widget/.test(n)) return 'widget';
  return null;
}

/** Which phase a checklist item describes, from its wording. */
export function taskPhase(text: string): Phase | null {
  const t = text.toLowerCase();
  if (/verif|screenshot|preview|render|\bqa\b|\btest(s|ed|ing)?\b/.test(t)) return 'verify';
  if (/\b(check|review|inspect|look)\b.*\b(site|brand|existing|theme|info)\b|site info|existing/.test(t)) return 'inspect';
  if (/elementor|\bpage and\b|and (add|place)|\bplace\b/.test(t)) return 'page';
  if (/\bimages?\b|\bmedia\b|photo|\bassets?\b/.test(t)) return 'media';
  if (/widget|build|component|section|css|html|style|write|code/.test(t)) return 'widget';
  if (/\bpage\b/.test(t)) return 'page';
  return null;
}

/**
 * Display-only correction for a checklist that has fallen behind the work.
 *
 * The agent often runs a phase's tools without re-emitting its list, so the
 * panel keeps showing the first task running while its tools are all done and
 * the next phase has started. While the run is live, the phase of the turn's
 * latest tool call decides which task is current: earlier tasks read completed,
 * that one in progress, later ones pending. It only ever moves FORWARD from what
 * the agent wrote, never closes the last task, and does nothing when a task or
 * tool can't be placed in a phase. Reads the whole turn, so it holds after a
 * reload too. The agent's own next list replaces it.
 *
 * "The phase reached" is the FURTHEST phase any tool of the turn has been in, not
 * the latest tool's. Tool calls bounce between phases (a screenshot, then a
 * lookup, then a page edit), and judging by the latest one made the list swing:
 * 7 queued, then 1 queued while a late-phase tool ran, then 7 queued again as soon
 * as an early-phase tool followed it. Progress is a ratchet; it never gives back.
 *
 * Two things keep the ratchet from over-counting. The scan starts at the agent's
 * latest list (`turnStartIdx` is passed as that message), so an earlier phase of
 * work cannot hold the display ahead of a list the agent has since rewritten. And
 * a verify-phase tool (a screenshot or navigate of the EXISTING site before
 * anything is built) only counts once a widget or page tool has run: otherwise one
 * early look at the site fixed the panel at "last task running, the rest done".
 */
export function advanceStaleTodos(
  todos: TodoItem[],
  sorted: Message[],
  turnStartIdx: number,
  isRunActive: boolean,
): TodoItem[] {
  if (!isRunActive || todos.length < 2) return todos;
  let currentRank = -1;
  let built = false; // a widget or page tool has run
  for (let i = Math.max(0, turnStartIdx); i < sorted.length; i++) {
    for (const tool of sorted[i].tools ?? []) {
      if (tool.name === 'TodoWrite' || isTaskListTool(tool.name)) continue;
      const p = toolPhase(tool);
      if (!p) continue;
      if (p === 'widget' || p === 'page') built = true;
      if (p === 'verify' && !built) continue;
      currentRank = Math.max(currentRank, PHASE_ORDER.indexOf(p));
    }
  }
  if (currentRank < 0) return todos;
  const phases = todos.map((t) => taskPhase(t.content));
  const agentAt = todos.findIndex((t) => t.status === 'in_progress');
  /* The first task at or after the current phase. A task that spans phases
     ("Add widgets to page and verify") reads as its later one, so an exact
     match alone would leave the list stuck a step behind. */
  const target = phases.findIndex((p) => p !== null && PHASE_ORDER.indexOf(p) >= currentRank);
  if (target === -1 || target <= Math.max(agentAt, 0) && agentAt !== -1) return todos;
  /* Judge each task by its OWN phase, so a list the agent ordered oddly (verify
     before the page step) still works: a task whose phase is already behind the
     current one is done, the target is current, everything else waits. */
  return todos.map((t, i) => {
    if (i === target) return { ...t, status: 'in_progress' as const };
    const ph = phases[i];
    const behind = ph !== null ? PHASE_ORDER.indexOf(ph) < currentRank : i < target;
    if (behind) return { ...t, status: 'completed' as const };
    return { ...t, status: t.status === 'completed' ? t.status : ('pending' as const) };
  });
}

/**
 * Tasks run one after another. While a run is live, a list with several tasks
 * "in progress" (the agent flipped many at once, or never closed the earlier ones
 * when it started a later one) reads as: the FIRST unfinished task is the current
 * one, everything after it waits. Display-only; a list with one (or no) running
 * task is returned as is, and nothing is ever moved backward from completed.
 */
export function enforceSequentialTasks(todos: TodoItem[], isRunActive: boolean): TodoItem[] {
  if (!isRunActive) return todos;
  if (todos.filter((t) => t.status === 'in_progress').length < 2) return todos;
  let seen = false;
  return todos.map((t) => {
    if (t.status !== 'in_progress') return t;
    if (!seen) { seen = true; return t; }
    return { ...t, status: 'pending' as const };
  });
}

/** Tool steps of the current turn that belong to a task, matched by phase (all of
 *  the turn's tools when the task's wording can't be placed). */
export function fallbackSubSteps(
  taskText: string,
  sorted: Message[],
  turnStartIdx: number,
  /** Tools (`msgIdx:toolIdx`) already shown under an earlier task: not repeated here. */
  claimed?: Set<string>,
): TodoSubStep[] {
  const phase = taskPhase(taskText);
  const out: TodoSubStep[] = [];
  for (let i = Math.max(0, turnStartIdx); i < sorted.length; i++) {
    const tools = sorted[i].tools ?? [];
    for (let j = 0; j < tools.length; j++) {
      const tool = tools[j];
      if (tool.name === 'TodoWrite' || isTaskListTool(tool.name)) continue;
      if (phase && toolPhase(tool) !== phase) continue;
      const key = `${i}:${j}`;
      if (claimed?.has(key)) continue;
      claimed?.add(key);
      const status: TodoSubStep['status'] =
        tool.status === 'success' || tool.status === 'error' ? 'completed'
          : tool.status === 'running' || tool.status === 'pending' ? 'running' : 'queued';
      out.push({ toolName: tool.name, content: formatToolDescription(tool), status });
    }
  }
  return out;
}

function basename(path: string): string {
  return path.split('/').pop() || path;
}

function formatToolDescription(tool: ToolUse): string {
  const input = tool.input as Record<string, unknown> | undefined;
  if (!input) return tool.displayName || tool.name;
  switch (tool.name) {
    case 'Read':
      return `Read ${basename(String(input.file_path || ''))}`;
    case 'Edit':
    case 'Write':
      return `${tool.name} ${basename(String(input.file_path || ''))}`;
    case 'Glob':
      return `Glob ${String(input.pattern || '')}`;
    case 'Grep':
      return `Grep "${String(input.pattern || '')}"`;
    case 'Bash': {
      const cmd = String(input.command || '');
      return `Bash ${cmd.slice(0, 40)}${cmd.length > 40 ? '…' : ''}`;
    }
    case 'WebFetch':
    case 'WebSearch':
      return `${tool.name} ${String(input.query || input.url || '').slice(0, 50)}`;
    default:
      return tool.displayName || tool.name;
  }
}
