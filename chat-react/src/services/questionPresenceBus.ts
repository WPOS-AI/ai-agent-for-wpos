/**
 * Tiny external store tracking whether any ACTIVE "Questions for you" pill is
 * currently shown. QuestionBlock lives deep in the message list, but surfaces
 * near the chat input (ChatInput's NotificationStack) need to know a question
 * is pending — e.g. to auto-collapse the Tasks panel. Rather than prop-drill
 * or thread context through the whole tree, QuestionBlock registers presence
 * while its pill is active and ChatInput reads the count via useSyncExternalStore.
 *
 *   - QuestionBlock: `const release = questionPresenceBus.register(); ... release()`
 *     (call register on mount-while-active, release on unmount/answer).
 *   - ChatInput: `useSyncExternalStore(subscribe, getSnapshot) > 0`.
 *
 * It also carries the other two directions. `requestCollapse()` asks an open
 * question to fold back to its pill, which ChatInput calls when the
 * annotations strip opens so the two do not stack above the composer; and
 * `announceExpand()` is the mirror, fired when the user opens the question by
 * hand, which puts the pickers away for the same reason.
 */
type Listener = () => void;

const listeners = new Set<Listener>();
let activeCount = 0;

/* Separate channel, separate listeners: asking the question to fold away is
   not a change in whether one is present, and sharing the set would re-render
   every presence reader on each request. A counter rather than a boolean so
   two requests in a row are two events; the question can be reopened by hand
   in between and the next request still lands. */
const collapseListeners = new Set<Listener>();
let collapseTick = 0;

/* And the same again for the opposite request. Its own set, for the same
   reason: nothing that reads one of these three wants the other two. */
const expandListeners = new Set<Listener>();
let expandTick = 0;

function emit(): void {
  for (const fn of listeners) {
    try { fn(); } catch { /* keep other subscribers alive */ }
  }
}

export const questionPresenceBus = {
  /** Mark one active question present; returns a release fn (idempotent). */
  register(): () => void {
    activeCount += 1;
    emit();
    let released = false;
    return () => {
      if (released) return;
      released = true;
      activeCount = Math.max(0, activeCount - 1);
      emit();
    };
  },
  subscribe(fn: Listener): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
  getSnapshot(): number {
    return activeCount;
  },

  /** Ask any open question to collapse to its pill. Used when another panel
   *  above the composer opens and would otherwise stack on top of it. */
  requestCollapse(): void {
    collapseTick += 1;
    for (const fn of collapseListeners) {
      try { fn(); } catch { /* keep other subscribers alive */ }
    }
  },
  subscribeCollapse(fn: Listener): () => void {
    collapseListeners.add(fn);
    return () => { collapseListeners.delete(fn); };
  },
  getCollapseTick(): number {
    return collapseTick;
  },

  /** Say that a question has just been opened by hand, so whatever else is
   *  stacked above the composer can get out of its way. Deliberately NOT
   *  fired when a question mounts already expanded: that arrives at the same
   *  moment as the presence count, which is what asks an open picker to fold
   *  the question away, and the two requests would cancel into both being
   *  shut. Only a deliberate open sends this. */
  announceExpand(): void {
    expandTick += 1;
    for (const fn of expandListeners) {
      try { fn(); } catch { /* keep other subscribers alive */ }
    }
  },
  subscribeExpand(fn: Listener): () => void {
    expandListeners.add(fn);
    return () => { expandListeners.delete(fn); };
  },
  getExpandTick(): number {
    return expandTick;
  },
};
