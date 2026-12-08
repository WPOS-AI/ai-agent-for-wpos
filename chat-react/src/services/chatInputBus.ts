/**
 * Tiny pub/sub for poking text into the active <ChatInput> textarea from
 * anywhere in the app. ChatInput holds its `value` in local state (so the
 * textarea stays cheap), which means panels deeper in the right-panel
 * stack can't reach in via props or context. This bus is the bridge:
 *
 *   - ChatInput subscribes once on mount, appends every emitted string
 *     to its current input (with a separating space).
 *   - Callers anywhere (e.g. SkillsCatalogPanel's "Use in chat" kebab)
 *     just call `chatInputBus.emit('@my-skill ')` to drop a trigger
 *     phrase into the composer. No prop drilling, no context churn.
 *
 * If we ever support multiple composers simultaneously, the latest
 * subscriber wins — which is also the visible/focused one in every flow
 * we have today.
 */
/** `submit`: send it as the message right away (one action, e.g. "Read my
 *  site"), instead of adding it to the box for the user to send.
 *  `starter`: a first-run starter prompt. It goes in the box, never sent, and
 *  the composer selects its first `[bracketed]` placeholder so the user can
 *  type over it (see services/firstRunSuggestions). */
type Listener = (text: string, opts?: { submit?: boolean; starter?: boolean }) => void;

const listeners = new Set<Listener>();

export const chatInputBus = {
  subscribe(fn: Listener): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
  emit(text: string): void {
    if (!text) return;
    for (const fn of listeners) {
      try { fn(text); } catch { /* keep other subscribers alive */ }
    }
  },
  /** Put a first-run starter prompt in the composer for the user to finish
   *  and send. Unlike `emit`, it replaces an untouched earlier starter (so
   *  trying a second card does not stack two prompts) and selects the first
   *  `[placeholder]`. A draft the user typed is never replaced, only added to. */
  starter(text: string): void {
    if (!text) return;
    for (const fn of listeners) {
      try { fn(text, { starter: true }); } catch { /* keep other subscribers alive */ }
    }
  },
  /** Send `text` as the next message at once. When it can't go out cleanly
   *  on its own (see `canSubmitAlone`) the composer puts it in the box
   *  instead, for the user to send. */
  submit(text: string): void {
    if (!text) return;
    for (const fn of listeners) {
      try { fn(text, { submit: true }); } catch { /* keep other subscribers alive */ }
    }
  },
};

/** What the composer has going on when a `submit` arrives. */
export interface ComposerState {
  /** A task is running in this chat. */
  busy: boolean;
  disconnected: boolean;
  /** An attachment is still uploading. */
  uploading: boolean;
  /** Files, skills and referenced chats waiting in the tray. */
  trayItems: number;
}

/**
 * Whether a `submit` can go straight out as its own message. Not while a task
 * runs, the connection is down or an upload is in flight (the composer's own
 * send refuses those too), and not while the tray holds anything: sending
 * takes the tray with it, so the owner's attachments would ride along with
 * the request and vanish from their draft.
 */
export function canSubmitAlone(s: ComposerState): boolean {
  return !s.busy && !s.disconnected && !s.uploading && s.trayItems === 0;
}
