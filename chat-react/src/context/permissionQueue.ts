/**
 * Permission prompts are answered one at a time. A request that arrives while
 * another is on screen must not replace it: replacing leaves the first
 * request unanswered until the backend times it out (and, for a gated request,
 * silently drops the human-approval prompt). New requests wait in a FIFO
 * queue and are shown when the current one is answered or expires.
 */
import type { PermissionRequest } from '../types';

export interface PermissionQueueState {
  current: PermissionRequest | null;
  queue: PermissionRequest[];
}

/** Show `req` now if nothing is showing, otherwise queue it (a repeated requestId is ignored). */
export function enqueuePermission(state: PermissionQueueState, req: PermissionRequest): PermissionQueueState {
  if (!state.current) return { current: req, queue: state.queue };
  if (state.current.requestId === req.requestId || state.queue.some((q) => q.requestId === req.requestId)) {
    return state;
  }
  return { current: state.current, queue: [...state.queue, req] };
}

/** The current request was answered or expired: show the next one, if any. */
export function advancePermission(state: PermissionQueueState): PermissionQueueState {
  const [next, ...rest] = state.queue;
  return { current: next ?? null, queue: rest };
}

/** The backend gave up on `requestId`: drop it wherever it is. */
export function expirePermission(state: PermissionQueueState, requestId: string): PermissionQueueState {
  if (state.current && state.current.requestId === requestId) return advancePermission(state);
  if (!state.queue.some((q) => q.requestId === requestId)) return state;
  return { current: state.current, queue: state.queue.filter((q) => q.requestId !== requestId) };
}
