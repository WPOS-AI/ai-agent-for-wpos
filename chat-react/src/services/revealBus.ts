/**
 * revealBus — a tiny module-level signal for "some assistant message is still
 * writing itself out on screen".
 *
 * The streaming reveal (useSmoothStream) keeps animating text for a beat AFTER
 * the turn stops processing. Without this signal the per-turn footer ("Worked
 * for Xs / N credits") and the questionnaire panels settle the instant
 * `isProcessing` goes false, i.e. while the response is still typing.
 *
 * It tracks a SET of currently-revealing message ids, not a single boolean, so a
 * multi-segment turn is race-free: when a new segment starts revealing and an
 * earlier one finishes, the earlier one deleting its id can never clobber the
 * new one's "still revealing" (each message owns its own id). `get()` is true
 * while any id is present. useSmoothStream adds its id while it advances and
 * removes it once caught up (or on unmount).
 */
type Listener = () => void;

const revealing = new Set<string>();
const listeners = new Set<Listener>();
// What the latest assistant message has rendered so far (the smoothed prefix).
let shownText = '';

export const revealBus = {
  set(id: string, on: boolean): void {
    const wasActive = revealing.size > 0;
    if (on) revealing.add(id);
    else revealing.delete(id);
    if ((revealing.size > 0) !== wasActive) listeners.forEach((l) => l());
  },
  /** getSnapshot for useSyncExternalStore: is anything revealing right now. */
  get(): boolean {
    return revealing.size > 0;
  },
  /** The latest assistant message's rendered text, so Stop can save what the user saw. */
  setShown(text: string): void { shownText = text; },
  getShown(): string { return shownText; },
  subscribe(l: Listener): () => void {
    listeners.add(l);
    return () => { listeners.delete(l); };
  },
};
