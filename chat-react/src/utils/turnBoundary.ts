import type { Message } from '../types';

/** The two fields that decide whether a message opens a turn. */
type TurnCandidate = Pick<Message, 'role' | 'steerState'>;

/**
 * Whether this message STARTS a turn.
 *
 * Every user message did, until mid-run steering (#1290 A). A message typed
 * into a turn that is already running is an extra instruction to work already
 * underway — the agent folds it into the same run, and the backend never opens
 * a second one for it. Counting it as a boundary is what made the second
 * message look like it had killed the first:
 *
 *  • The Tasks panel is scoped to "assistant messages after the last user
 *    message", so the running checklist emptied the instant the steer landed —
 *    the first message's whole plan vanished off the screen.
 *  • The chat splits the transcript into one slot per user message, so the run
 *    in progress was cut in two: the first slot read as a finished turn and the
 *    second as the live one.
 *  • The waiting indicator re-armed against the new message, so the turn looked
 *    like it had restarted from nothing.
 *
 * None of those had actually stopped the run. They just described it wrongly,
 * which is indistinguishable from the run having stopped.
 */
export function startsNewTurn(msg: TurnCandidate): boolean {
  return msg.role === 'user' && (!msg.steerState || msg.steerState === 'next_turn');
}

/**
 * Index of the message that started the CURRENT turn, or -1 when none has.
 *
 * `messages` must be in chronological order — callers that sort, sort first.
 */
export function lastTurnStartIndex(messages: readonly TurnCandidate[]): number {
  for (let i = messages.length - 1; i >= 0; i--) {
    if (startsNewTurn(messages[i])) return i;
  }
  return -1;
}

/**
 * Rescue steers that a reload left stranded at the bottom of their turn.
 *
 * THE ORDER WE WANT (Atif) is plain chronological: the prompt, the reply it
 * got, then the correction typed later, then the reply to THAT. Live streaming
 * already does exactly this — a steer lands at the end of the list and the next
 * assistant bubble opens below it — and this function must never disturb it.
 *
 * A reload cannot always reproduce it, because the backend persists a turn's
 * whole output as ONE assistant row stamped when the response STARTED: it saves
 * the bubble on the first chunk and upserts the finished text into that same
 * row minutes later. A correction typed into the middle of that turn is written
 * afterwards, so it sorts BELOW the reply that answers it, and the user reloads
 * to find their message at the very bottom with nothing underneath it — exactly
 * as if the agent had ignored it. (It also leaves the transcript ending on a
 * user message, which is what makes the backend's "your previous message wasn't
 * answered" banner fire on every reconnect after a steer.)
 *
 * So the rule is deliberately narrow: a steer moves ONLY when its turn has no
 * assistant message after it at all. That is the stranded case and nothing
 * else. A steer that already has a reply below it — which is every steer once
 * the backend splits the row per steer, and the real fix — is left exactly
 * where it is, so chronological order survives untouched.
 *
 * Messages outside a turn (a steer with no prompt before it, from a truncated
 * history) keep their place rather than being dropped.
 */
export function orderRestoredMessages<T extends TurnCandidate>(messages: readonly T[]): T[] {
  /* Which steers are stranded: no assistant message between them and the end of
     their turn. Scanned back-to-front so one pass answers it for every steer —
     `seenAssistant` resets at each turn start. */
  const stranded = new Set<number>();
  let seenAssistant = false;
  for (let i = messages.length - 1; i >= 0; i--) {
    const msg = messages[i];
    if (startsNewTurn(msg)) {
      seenAssistant = false;
    } else if (msg.role === 'assistant') {
      seenAssistant = true;
    } else if (msg.role === 'user' && msg.steerState === 'delivered' && !seenAssistant) {
      stranded.add(i);
    }
  }
  if (stranded.size === 0) return messages.slice();

  const out: T[] = [];
  // Where a stranded steer belongs: just past its turn's prompt and any steers
  // already lifted behind it.
  let insertAt = 0;
  messages.forEach((msg, i) => {
    if (startsNewTurn(msg)) {
      out.push(msg);
      insertAt = out.length;
    } else if (stranded.has(i)) {
      out.splice(insertAt, 0, msg);
      insertAt += 1;
    } else {
      out.push(msg);
    }
  });
  return out;
}
