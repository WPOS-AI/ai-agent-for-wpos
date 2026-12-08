import type { TodoItem } from '../types';

/**
 * When the Tasks panel above the composer is on screen.
 *
 * Three independent reasons to hide it:
 *
 *  1. No plan at all — nothing to show.
 *  2. The user STOPPED the run (#736). Stopped/queued tasks aren't wanted any
 *     more, so `runStopped` suppresses the panel until a new run starts —
 *     `isRunActive` is what un-suppresses it, so a resumed/auto-resumed run
 *     brings the panel back without waiting for the next send.
 *  3. Nothing is left incomplete. The panel used to persist for the rest of the
 *     turn as a dim "N completed" strip; in practice it just sat there taking a
 *     row of space until the next send, so it now goes the moment the last task
 *     lands.
 *
 *  (3) only applies once the run has ended. It used to apply mid-run too, so a
 *  plan that read all-complete for a beat — every todo done, the agent about to
 *  append more, or a fresh TodoWrite replacing the list — hid the panel and
 *  brought it straight back. In real runs that happened several times per
 *  task and read as the task box opening again and again (PostHog replay,
 *  Oct 2026). Keeping it up until the run ends means it opens once per run;
 *  the cost is a completed checklist on screen while the agent writes its
 *  summary.
 *
 *  The turn boundary still clears it as before: the todo sources are scoped to
 *  messages after the last user message, so the next send empties the list.
 */
export function isTasksPanelVisible(
  todos: TodoItem[],
  opts: { isRunActive: boolean; runStopped: boolean },
): boolean {
  if (todos.length === 0) return false;
  if (opts.runStopped && !opts.isRunActive) return false;
  if (opts.isRunActive) return true;
  // The run ended without being stopped, so it finished: whatever the plan
  // still reads (one task running, others queued) is settled as done.
  return false;
}
