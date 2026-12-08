import * as React from 'react';
import type { Message, TodoItem } from '../types';
import { collectTodoSnapshots, settleTodosAtRunEnd } from '../utils/todosBlock';
import { lastTurnStartIndex } from '../utils/turnBoundary';

interface UseTodosReturn {
  currentTodos: TodoItem[];
  completedCount: number;
  totalCount: number;
  hasActiveTodos: boolean;
}

/**
 * Extract and track todos from TodoWrite tool calls in messages.
 * Scans messages in reverse to find the most recent TodoWrite tool.
 *
 * `isRunActive` = the agent is genuinely still working (WS run in flight or a
 * message still streaming). When it's false, the run has ended — but the agent
 * regularly finishes without a final TodoWrite that ticks off the rows it left
 * behind, leaving the whole UI stuck in "building" mode (cooking loader up,
 * Tasks panel reading "1 active", the "Task completed" banner never firing).
 * Once the run is idle we therefore settle every unfinished todo so all
 * consumers agree the turn is over — see settleTodosAtRunEnd for which statuses
 * that covers and why. Defaults to `true` (no reconciliation) for callers that
 * don't track run state.
 */
export function useTodos(messages: Message[], isRunActive = true): UseTodosReturn {
  const rawTodos = React.useMemo(() => {
    // Sorted because the Task* source accumulates forward across the turn, so
    // creates have to be folded in before the updates that reference them.
    const sorted = [...messages].sort((a, b) => a.timestamp - b.timestamp);

    // Only consider assistant messages from the CURRENT turn (after the
    // message that STARTED it). Without this bound, a killed turn's stale
    // ```todos block stays "current" forever and resurfaces once runStopped
    // is re-armed by the next sendMessage — see #stale-tasks-on-resend.
    // A mid-run steer is not a boundary: it rides the running turn, and
    // counting it emptied the panel the moment the user typed (turnBoundary).
    const lastUserIdx = lastTurnStartIndex(sorted);

    // Latest of the three sources: a ```todos block (headless path), a TodoWrite
    // tool, or accumulated TaskCreate/TaskUpdate calls. Messages rehydrated from
    // the DB only count while a run is genuinely live — otherwise a page refresh
    // would resurrect the last turn's checklist (see collectTodoSnapshots).
    const snapshots = collectTodoSnapshots(sorted, lastUserIdx, isRunActive);
    return snapshots.length ? snapshots[snapshots.length - 1].todos : [];
  }, [messages, isRunActive]);

  // Settle whatever the agent left unfinished once the run is idle (see the doc
  // comment above). While the run is live we leave statuses as-is.
  const currentTodos = React.useMemo(
    () => settleTodosAtRunEnd(rawTodos, isRunActive),
    [rawTodos, isRunActive],
  );

  const completedCount = React.useMemo(
    () => currentTodos.filter((t) => t.status === 'completed').length,
    [currentTodos]
  );

  const totalCount = currentTodos.length;

  const hasActiveTodos = React.useMemo(
    () => currentTodos.some((t) => t.status === 'in_progress'),
    [currentTodos]
  );

  return {
    currentTodos,
    completedCount,
    totalCount,
    hasActiveTodos,
  };
}
